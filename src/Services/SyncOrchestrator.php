<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Repositories\DepartmentRepository;
use Adis\Repositories\EmployeeRepository;
use Adis\Repositories\SyncLogRepository;
use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Utils\BatchProcessor;
use Adis\Utils\MemoryMonitor;

final class SyncOrchestrator
{
    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private DepartmentRepository $departmentRepository,
        private EmployeeRepository $employeeRepository,
        private SyncLogRepository $syncLogRepository,
        private Config $config,
        private Logger $logger,
        private BatchProcessor $batchProcessor,
        private MemoryMonitor $memoryMonitor
    ) {}

    /**
     * Run a synchronization job.
     */
    public function run(string $mode = 'normal'): array
    {
        $startTime = microtime(true);
        $this->memoryMonitor->getCurrentUsage();

        $this->logger->info('Sync started', ['mode' => $mode]);

        try {
            // Ensure temporary AD containers exist before sync work starts.
            $tmpCleanup = new TmpCleanupService(
                $this->ldapAdapter,
                $this->config,
                $this->logger,
                $this->departmentRepository,
                $this->employeeRepository
            );
            $tmpCleanup->ensureTmpContainers();

            // Load the department tree and count users without loading every user row.
            $dbDepartments = $this->departmentRepository->fetchActiveDepartments();
            $dbUserTotal = $this->employeeRepository->countActiveEmployees();

            $syncResults = [
                'mode' => $mode,
                'departments' => ['total' => count($dbDepartments)],
                'users' => ['total' => $dbUserTotal],
            ];

            if ($mode === 'consistency') {
                // Consistency mode compares DB data with paged AD data.
                $syncResults = $this->runConsistencyMode($dbDepartments, $syncResults);
            } elseif ($mode === 'mock') {
                $syncResults = $this->runNormalMode($dbDepartments, $syncResults);
            } else {
                // Normal mode keeps AD reads targeted and processes DB users by page.
                $syncResults = $this->runNormalMode($dbDepartments, $syncResults);
            }

            // Clean up expired temporary AD data.
            $cleanupResults = $tmpCleanup->cleanup();
            $syncResults['cleanup'] = $cleanupResults;

            // Record performance and sync results.
            $endTime = microtime(true);
            $duration = round($endTime - $startTime, 2);
            $peakMemory = $this->memoryMonitor->getPeakUsageMB();

            $syncResults['performance'] = [
                'duration_seconds' => $duration,
                'peak_memory_mb' => $peakMemory,
            ];

            $this->logSyncResults($syncResults);

            $alerts = new SyncAlertService($this->config, $this->logger);
            $summary = SyncAlertService::summarizeResults($syncResults);
            if ($summary['partial']) {
                $alerts->notify('partial', [
                    'mode' => $mode,
                    'message' => $summary['message'],
                    'error_count' => $summary['error_count'],
                ]);
                $this->logger->warning('Sync completed with partial failures', $syncResults);
            } else {
                $alerts->clear();
                $this->logger->info('Sync completed successfully', $syncResults);
            }

            return $syncResults;
        } catch (\Exception $e) {
            $this->logger->error('Sync failed', ['error' => $e->getMessage()]);

            // Record failed sync results before rethrowing.
            $this->logSyncResults([
                'mode' => $mode,
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'performance' => [
                    'duration_seconds' => round(microtime(true) - $startTime, 2),
                    'peak_memory_mb' => $this->memoryMonitor->getPeakUsageMB(),
                ],
            ]);

            (new SyncAlertService($this->config, $this->logger))->notify('failed', [
                'mode' => $mode,
                'message' => $e->getMessage(),
                'error_count' => 1,
            ]);

            throw $e;
        }
    }

    /**
     * Run normal sync mode with targeted AD reads and paged DB user processing.
     */
    private function runNormalMode(array $dbDepartments, array $syncResults): array
    {
        $this->logger->info('Running normal mode sync');

        $adDepartments = [];

        // Synchronize departments first so user parent OUs exist.
        $ouSync = new OuSyncService(
            $this->ldapAdapter,
            $this->departmentRepository,
            $this->employeeRepository,
            $this->config,
            $this->logger,
            $this->batchProcessor,
            $this->memoryMonitor
        );

        $deptResults = $ouSync->syncTree($dbDepartments, $adDepartments);
        $syncResults['departments'] = array_merge($syncResults['departments'], $deptResults);

        // Synchronize users in configurable DB pages.
        $userSync = new UserSyncService(
            $this->ldapAdapter,
            $this->employeeRepository,
            $this->departmentRepository,
            $this->config,
            $this->logger,
            $this->batchProcessor,
            $this->memoryMonitor
        );

        $userResults = $userSync->syncUsersPaged(
            (int)$this->config->get('sync.user_page_size', 10000),
            (int)$this->config->get('sync.ldap_page_size', 1000)
        );
        $syncResults['users'] = array_merge($syncResults['users'], $userResults);

        return $syncResults;
    }

    /**
     * Run consistency mode. AD users are read by pages, never as one full array.
     */
    private function runConsistencyMode(array $dbDepartments, array $syncResults): array
    {
        $this->logger->info('Running consistency mode - comparing AD and DB');

        $adDepartments = $this->collectPagedOuData();
        $adUsers = $this->collectPagedUserData();
        $dbUsers = $this->employeeRepository->fetchActiveEmployees();

        $syncResults['ad_data'] = [
            'departments' => count($adDepartments),
            'users' => count($adUsers),
            'ad_only_users' => 0,
        ];

        // Detect department and user deltas using DB as the source of truth.
        $deltaDetector = new DeltaDetector($this->logger);
        $deptChanges = $deltaDetector->detectDepartmentChanges($dbDepartments, $adDepartments);
        $userChanges = $deltaDetector->detectUserChanges($dbUsers, $adUsers);

        $syncResults['changes'] = [
            'departments' => $deptChanges,
            'users' => $userChanges,
        ];

        $this->recordConsistencySnapshots($deptChanges, $userChanges, $dbDepartments, $dbUsers, $adDepartments, $adUsers, $deltaDetector);

        // Apply the normal DB-to-AD sync after consistency checks.
        $syncResults = $this->runNormalMode($dbDepartments, $syncResults);

        // Report AD-only records. User report items are capped to avoid memory growth.
        $adOnlyUsers = $this->findAdOnlyUsersPaged();
        $syncResults['ad_data']['users'] = $adOnlyUsers['total'];
        $syncResults['ad_data']['ad_only_users'] = $adOnlyUsers['ad_only_total'];

        $syncResults['ad_only_data'] = [
            'departments' => $this->findAdOnlyDepartments($dbDepartments, $adDepartments),
            'users' => $adOnlyUsers['items'],
        ];

        return $syncResults;
    }

    /**
     * Move or delete records that were marked as deleted in DB.
     */
    public function handleDeletions(): array
    {
        $this->logger->info('Handling deletions');

        $results = [
            'departments_moved_to_tmp' => 0,
            'users_moved_to_tmp' => 0,
            'errors' => []
        ];

        try {
            $adDepartments = $this->collectPagedOuData();

            // Handle deleted departments.
            $ouSync = new OuSyncService(
                $this->ldapAdapter,
                $this->departmentRepository,
                $this->employeeRepository,
                $this->config,
                $this->logger,
                $this->batchProcessor,
                $this->memoryMonitor
            );

            $deptResults = $ouSync->handleDeletedDepartments($adDepartments);
            $results['departments_moved_to_tmp'] = $deptResults['moved_to_tmp'];
            $results['errors'] = array_merge($results['errors'], $deptResults['errors']);

            // Handle deleted users using paged AD reads.
            $userSync = new UserSyncService(
                $this->ldapAdapter,
                $this->employeeRepository,
                $this->departmentRepository,
                $this->config,
                $this->logger,
                $this->batchProcessor,
                $this->memoryMonitor
            );

            $userResults = $userSync->handleDeletedUsersPaged((int)$this->config->get('sync.ldap_page_size', 1000));
            $results['users_moved_to_tmp'] = $userResults['moved_to_tmp'];
            $results['errors'] = array_merge($results['errors'], $userResults['errors']);
        } catch (\Exception $e) {
            $this->logger->error('Deletion handling failed', ['error' => $e->getMessage()]);
            $results['errors'][] = $e->getMessage();
        }

        $this->logger->info('Deletion handling completed', $results);

        return $results;
    }

    /**
     * Persist a compact sync result summary.
     */
    private function logSyncResults(array $results): void
    {
        $logData = [
            'sync_type' => 'full',
            'mode' => $results['mode'] ?? 'normal',
            'total_departments' => $results['departments']['total'] ?? 0,
            'total_employees' => $results['users']['total'] ?? 0,
            'created_departments' => $results['departments']['created'] ?? 0,
            'updated_departments' => $results['departments']['updated'] ?? 0,
            'deleted_departments' => $results['departments']['deleted'] ?? 0,
            'created_employees' => $results['users']['created'] ?? 0,
            'updated_employees' => $results['users']['updated'] ?? 0,
            'deleted_employees' => $results['users']['deleted'] ?? 0,
            'moved_to_tmp_departments' => $results['departments']['moved_to_tmp'] ?? 0,
            'moved_to_tmp_employees' => $results['users']['moved_to_tmp'] ?? 0,
            'tmp_cleanup_departments' => $results['cleanup']['tmp_departments_deleted'] ?? 0,
            'tmp_cleanup_employees' => $results['cleanup']['tmp_users_deleted'] ?? 0,
            'start_time' => date('Y-m-d H:i:s'),
            'end_time' => date('Y-m-d H:i:s'),
            'duration_seconds' => $results['performance']['duration_seconds'] ?? 0,
            'memory_peak_mb' => $results['performance']['peak_memory_mb'] ?? 0,
            'status' => $results['status'] ?? 'success',
            'error_message' => $results['error_message'] ?? null,
        ];

        $this->syncLogRepository->record($logData);
    }

    /**
     * Find departments that exist only in AD.
     */
    private function findAdOnlyDepartments(array $dbDepartments, array $adDepartments): array
    {
        $dbGuids = array_flip(array_filter(array_column($dbDepartments, 'ad_object_guid')));
        $adOnly = [];

        foreach ($adDepartments as $adDept) {
            $guid = $adDept['objectGUID'] ?? '';
            if ($guid !== '' && !isset($dbGuids[$guid])) {
                $adOnly[] = $adDept;
            }
        }

        return $adOnly;
    }

    /**
     * Collect OUs through LDAP paging.
     */
    private function collectPagedOuData(): array
    {
        $baseDn = $this->config->get('ldap.base_dn');
        $pageSize = (int)$this->config->get('sync.ldap_page_size', 1000);
        $cookie = null;
        $entries = [];

        do {
            $page = $this->ldapAdapter->searchOuFullPaged($baseDn, $pageSize, $cookie);
            $entries = array_merge($entries, $page['entries']);
            $cookie = $page['cookie'];
        } while ($page['has_more']);

        return $entries;
    }

    /**
     * Collect users through LDAP paging.
     */
    private function collectPagedUserData(): array
    {
        $baseDn = $this->config->get('ldap.base_dn');
        $pageSize = (int)$this->config->get('sync.ldap_page_size', 1000);
        $cookie = null;
        $entries = [];

        do {
            $page = $this->ldapAdapter->searchUsersFullPaged($baseDn, $pageSize, $cookie);
            $entries = array_merge($entries, $page['entries']);
            $cookie = $page['cookie'];
        } while ($page['has_more']);

        return $entries;
    }

    /**
     * Persist consistency comparison snapshots when the table exists.
     */
    private function recordConsistencySnapshots(
        array $deptChanges,
        array $userChanges,
        array $dbDepartments,
        array $dbUsers,
        array $adDepartments,
        array $adUsers,
        DeltaDetector $deltaDetector
    ): void {
        if (!$this->syncLogRepository->consistencySnapshotsAvailable()) {
            $this->logger->error('consistency_snapshots table is missing; consistency comparison results will not be recorded.');
            return;
        }

        $adDeptByGuid = [];
        foreach ($adDepartments as $adDept) {
            $guid = (string)($adDept['objectGUID'] ?? '');
            if ($guid !== '') {
                $adDeptByGuid[$guid] = $adDept;
            }
        }

        $adUserByGuid = [];
        $adUserBySam = [];
        foreach ($adUsers as $adUser) {
            $guid = (string)($adUser['objectGUID'] ?? '');
            if ($guid !== '') {
                $adUserByGuid[$guid] = $adUser;
            }
            $sam = strtolower((string)($adUser['samAccountName'] ?? $adUser['samaccountname'] ?? ''));
            if ($sam !== '') {
                $adUserBySam[$sam] = $adUser;
            }
        }

        foreach (['create' => $deptChanges['create'] ?? [], 'update' => $deptChanges['update'] ?? []] as $reason => $rows) {
            foreach ($rows as $dbDept) {
                $guid = (string)($dbDept['ad_object_guid'] ?? '');
                $adDept = $guid !== '' ? ($adDeptByGuid[$guid] ?? []) : [];
                $this->syncLogRepository->recordConsistencySnapshot([
                    'snapshot_type' => 'consistency',
                    'target_type' => 'department',
                    'ad_object_guid' => $guid !== '' ? $guid : ($adDept['objectGUID'] ?? null),
                    'ad_dn' => $adDept['dn'] ?? ($dbDept['ad_dn'] ?? null),
                    'ad_data' => $adDept,
                    'db_data' => $dbDept,
                    'diff_summary' => [
                        'action' => $reason,
                        'db_hash' => $deltaDetector->computeDataHash($dbDept),
                    ],
                    'conflict_reason' => $reason,
                ]);
            }
        }

        foreach (['create' => $userChanges['create'] ?? [], 'update' => $userChanges['update'] ?? []] as $reason => $rows) {
            foreach ($rows as $dbUser) {
                $guid = (string)($dbUser['ad_object_guid'] ?? '');
                $adUser = $guid !== '' ? ($adUserByGuid[$guid] ?? []) : [];
                if ($adUser === []) {
                    $sam = strtolower((string)($dbUser['employee_id'] ?? ''));
                    $adUser = $sam !== '' ? ($adUserBySam[$sam] ?? []) : [];
                }

                $this->syncLogRepository->recordConsistencySnapshot([
                    'snapshot_type' => 'consistency',
                    'target_type' => 'employee',
                    'ad_object_guid' => $guid !== '' ? $guid : ($adUser['objectGUID'] ?? null),
                    'ad_dn' => $adUser['dn'] ?? ($dbUser['ad_dn'] ?? null),
                    'ad_data' => $adUser,
                    'db_data' => $dbUser,
                    'diff_summary' => [
                        'action' => $reason,
                        'db_hash' => $deltaDetector->computeDataHash($dbUser),
                    ],
                    'conflict_reason' => $reason,
                ]);
            }
        }
    }

    /**
     * Find AD-only users through LDAP paging and cap returned detail rows.
     */
    private function findAdOnlyUsersPaged(): array
    {
        $baseDn = $this->config->get('ldap.base_dn');
        $pageSize = (int)$this->config->get('sync.ldap_page_size', 1000);
        $cookie = null;
        $adOnly = [];
        $total = 0;
        $adOnlyTotal = 0;
        $truncated = false;

        do {
            $page = $this->ldapAdapter->searchUsersFullPaged($baseDn, $pageSize, $cookie, ['objectGUID', 'dn']);
            $total += count($page['entries']);

            foreach ($page['entries'] as $adUser) {
                $guid = $adUser['objectGUID'] ?? '';
                if ($guid !== '' && !$this->employeeRepository->existsActiveGuid($guid)) {
                    $adOnlyTotal++;
                    if (count($adOnly) < 1000) {
                        $adOnly[] = $adUser;
                    }
                }
            }

            if (!$truncated && count($adOnly) === 1000) {
                $truncated = true;
                $this->logger->warning('AD-only user report truncated', ['limit' => 1000]);
            }

            $cookie = $page['cookie'];
        } while ($page['has_more']);

        return ['total' => $total, 'ad_only_total' => $adOnlyTotal, 'items' => $adOnly];
    }
}
