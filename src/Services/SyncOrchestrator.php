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
     * 동기화 실행
     */
    public function run(string $mode = 'normal'): array
    {
        $startTime = microtime(true);
        $startMemory = $this->memoryMonitor->getCurrentUsage();

        $this->logger->info('Sync started', ['mode' => $mode]);

        try {
            // tmp 컨테이너 확인 및 생성
            $tmpCleanup = new TmpCleanupService($this->ldapAdapter, $this->config, $this->logger);
            $tmpCleanup->ensureTmpContainers();

            // DB 데이터 조회
            $dbDepartments = $this->departmentRepository->fetchActiveDepartments();
            $dbUsers = $this->employeeRepository->fetchActiveEmployees();

            $syncResults = [
                'mode' => $mode,
                'departments' => ['total' => count($dbDepartments)],
                'users' => ['total' => count($dbUsers)],
            ];

            if ($mode === 'consistency') {
                // 정합성 모드: AD와 DB 모두 조회하여 비교
                $syncResults = $this->runConsistencyMode($dbDepartments, $dbUsers, $syncResults);
            } elseif ($mode === 'mock') {
                $syncResults = $this->runNormalMode($dbDepartments, $dbUsers, $syncResults, true);
            } else {
                // 기본 모드: AD 조회 최소화
                $syncResults = $this->runNormalMode($dbDepartments, $dbUsers, $syncResults);
            }

            // tmp 데이터 정리
            $cleanupResults = $tmpCleanup->cleanup();
            $syncResults['cleanup'] = $cleanupResults;

            // 결과 로깅
            $endTime = microtime(true);
            $duration = round($endTime - $startTime, 2);
            $peakMemory = $this->memoryMonitor->getPeakUsageMB();

            $syncResults['performance'] = [
                'duration_seconds' => $duration,
                'peak_memory_mb' => $peakMemory,
            ];

            $this->logSyncResults($syncResults);

            $this->logger->info('Sync completed successfully', $syncResults);

            return $syncResults;

        } catch (\Exception $e) {
            $this->logger->error('Sync failed', ['error' => $e->getMessage()]);

            // 실패 로깅
            $this->logSyncResults([
                'mode' => $mode,
                'status' => 'error',
                'error_message' => $e->getMessage(),
                'performance' => [
                    'duration_seconds' => round(microtime(true) - $startTime, 2),
                    'peak_memory_mb' => $this->memoryMonitor->getPeakUsageMB(),
                ],
            ]);

            throw $e;
        }
    }

    /**
     * 기본 모드 실행 (AD 조회 최소화)
     */
    private function runNormalMode(array $dbDepartments, array $dbUsers, array $syncResults, bool $loadAdData = false): array
    {
        $this->logger->info('Running normal mode sync');

        $adDepartments = [];
        $adUsers = [];

        if ($loadAdData) {
            $baseDn = $this->config->get('ldap.base_dn');
            $adDepartments = $this->ldapAdapter->searchOuFull($baseDn);
            $adUsers = $this->ldapAdapter->searchUsersFull($baseDn);

            $syncResults['ad_data'] = [
                'departments' => count($adDepartments),
                'users' => count($adUsers),
            ];
        }

        // 부서 동기화
        $ouSync = new OuSyncService(
            $this->ldapAdapter,
            $this->departmentRepository,
            $this->config,
            $this->logger,
            $this->batchProcessor,
            $this->memoryMonitor
        );

        $deptResults = $ouSync->syncTree($dbDepartments, $adDepartments);
        $syncResults['departments'] = array_merge($syncResults['departments'], $deptResults);

        // 사용자 동기화
        $userSync = new UserSyncService(
            $this->ldapAdapter,
            $this->employeeRepository,
            $this->departmentRepository,
            $this->config,
            $this->logger,
            $this->batchProcessor,
            $this->memoryMonitor
        );

        $userResults = $userSync->syncUsers($dbUsers, $adUsers);
        $syncResults['users'] = array_merge($syncResults['users'], $userResults);

        return $syncResults;
    }

    /**
     * 정합성 모드 실행 (AD와 DB 비교 및 보고)
     */
    private function runConsistencyMode(array $dbDepartments, array $dbUsers, array $syncResults): array
    {
        $this->logger->info('Running consistency mode - comparing AD and DB');

        // AD 데이터 조회
        $adDepartments = $this->ldapAdapter->searchOuFull($this->config->get('ldap.base_dn'));
        $adUsers = $this->ldapAdapter->searchUsersFull($this->config->get('ldap.base_dn'));

        $syncResults['ad_data'] = [
            'departments' => count($adDepartments),
            'users' => count($adUsers),
        ];

        // Delta 감지 (DB 기준)
        $deltaDetector = new DeltaDetector($this->logger);
        $deptChanges = $deltaDetector->detectDepartmentChanges($dbDepartments, $adDepartments);
        $userChanges = $deltaDetector->detectUserChanges($dbUsers, $adUsers);

        $syncResults['changes'] = [
            'departments' => $deptChanges,
            'users' => $userChanges,
        ];

        // DB 기준으로 AD 업데이트 (기본 모드와 동일)
        $syncResults = $this->runNormalMode($dbDepartments, $dbUsers, $syncResults);

        // 추가: AD에만 있는 데이터 보고 (삭제되지 않은 데이터)
        $syncResults['ad_only_data'] = [
            'departments' => $this->findAdOnlyDepartments($dbDepartments, $adDepartments),
            'users' => $this->findAdOnlyUsers($dbUsers, $adUsers),
        ];

        return $syncResults;
    }

    /**
     * 삭제 처리 (삭제된 항목들을 tmp로 이동하거나 삭제)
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
            // AD의 모든 데이터 조회
            $adDepartments = $this->ldapAdapter->searchOuFull($this->config->get('ldap.base_dn'));
            $adUsers = $this->ldapAdapter->searchUsersFull($this->config->get('ldap.base_dn'));

            // 삭제된 부서 처리
            $ouSync = new OuSyncService(
                $this->ldapAdapter,
                $this->departmentRepository,
                $this->config,
                $this->logger,
                $this->batchProcessor,
                $this->memoryMonitor
            );

            $deptResults = $ouSync->handleDeletedDepartments($adDepartments);
            $results['departments_moved_to_tmp'] = $deptResults['moved_to_tmp'];
            $results['errors'] = array_merge($results['errors'], $deptResults['errors']);

            // 삭제된 사용자 처리
            $userSync = new UserSyncService(
                $this->ldapAdapter,
                $this->employeeRepository,
                $this->departmentRepository,
                $this->config,
                $this->logger,
                $this->batchProcessor,
                $this->memoryMonitor
            );

            $userResults = $userSync->handleDeletedUsers($adUsers);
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
     * 동기화 결과 로깅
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
     * AD에만 있는 부서 찾기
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
     * AD에만 있는 사용자 찾기
     */
    private function findAdOnlyUsers(array $dbUsers, array $adUsers): array
    {
        $dbGuids = array_flip(array_filter(array_column($dbUsers, 'ad_object_guid')));
        $adOnly = [];

        foreach ($adUsers as $adUser) {
            $guid = $adUser['objectGUID'] ?? '';
            if ($guid !== '' && !isset($dbGuids[$guid])) {
                $adOnly[] = $adUser;
            }
        }

        return $adOnly;
    }
}
