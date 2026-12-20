<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Repositories\EmployeeRepository;
use Adis\Repositories\DepartmentRepository;
use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Utils\BatchProcessor;
use Adis\Utils\DnHelper;
use Adis\Utils\MemoryMonitor;

final class UserSyncService
{
    private bool $syncHistoryAvailable = true;

    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private EmployeeRepository $employeeRepository,
        private DepartmentRepository $departmentRepository,
        private Config $config,
        private Logger $logger,
        private BatchProcessor $batchProcessor,
        private MemoryMonitor $memoryMonitor
    ) {}

    /**
     * 사용자 동기화
     */
    public function syncUsers(array $dbUsers, array $adUsers): array
    {
        $results = [
            'created' => 0,
            'updated' => 0,
            'moved_to_tmp' => 0,
            'unchanged' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        $this->ensureSyncHistoryAvailability();

        // 배치 처리로 생성/업데이트
        $this->batchProcessor->processInChunks($dbUsers, function($chunk) use (&$results, $adUsers) {
            foreach ($chunk as $user) {
                try {
                    $result = $this->syncUser($user, $adUsers);
                    if ($result === 'failed') {
                        $results['failed']++;
                        $results['errors'][] = [
                            'employee_id' => $user['id'],
                            'error' => 'User sync action failed'
                        ];
                    } elseif ($result === 'unchanged') {
                        $results['unchanged']++;
                    } else {
                        $results[$result]++;
                    }
                } catch (\Exception $e) {
                    $this->logger->error('User sync failed', [
                        'employee_id' => $user['id'],
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = [
                        'employee_id' => $user['id'],
                        'error' => $e->getMessage()
                    ];
                }
            }
        });

        // 삭제된 사용자 처리
        $deletedResults = $this->handleDeletedUsers($adUsers);
        $results = array_merge($results, $deletedResults);

        $this->logger->info('User sync completed', $results);

        return $results;
    }

    public function syncUsersPaged(int $pageSize, int $ldapPageSize): array
    {
        $results = [
            'created' => 0,
            'updated' => 0,
            'moved_to_tmp' => 0,
            'unchanged' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        $this->memoryMonitor->getCurrentUsage();
        $this->ensureSyncHistoryAvailability();

        $pageSize = max(1, $pageSize);
        $total = $this->employeeRepository->countActiveEmployees();

        for ($offset = 0; $offset < $total; $offset += $pageSize) {
            $dbUsers = $this->employeeRepository->fetchActiveEmployeesPage($pageSize, $offset);
            $this->logger->info('Processing user page', [
                'offset' => $offset,
                'page_size' => count($dbUsers),
                'total' => $total,
            ]);

            foreach ($dbUsers as $user) {
                try {
                    $result = $this->syncUser($user, []);
                    if ($result === 'failed') {
                        $results['failed']++;
                        $results['errors'][] = [
                            'employee_id' => $user['id'],
                            'error' => 'User sync action failed'
                        ];
                    } elseif ($result === 'unchanged') {
                        $results['unchanged']++;
                    } else {
                        $results[$result]++;
                    }
                } catch (\Exception $e) {
                    $this->logger->error('User sync failed', [
                        'employee_id' => $user['id'],
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = [
                        'employee_id' => $user['id'],
                        'error' => $e->getMessage()
                    ];
                }
            }

            unset($dbUsers);
            gc_collect_cycles();
        }

        $deletedResults = $this->handleDeletedUsersPaged($ldapPageSize);
        $results = array_merge($results, $deletedResults);

        $this->logger->info('User sync completed', $results);

        return $results;
    }

    /**
     * 개별 사용자 동기화
     */
    private function syncUser(array $user, array $adUsers): string
    {
        // 부서 DN 조회
        $departmentDn = $this->getDepartmentDn($user['department_id']);
        if (!$departmentDn) {
            $this->logger->warning('Department DN not found for user', [
                'user_id' => $user['id'],
                'department_id' => $user['department_id']
            ]);
            return 'failed';
        }

        $dn = $this->buildUserDn($user, $departmentDn);
        $guid = (string)($user['ad_object_guid'] ?? '');
        $existingUser = $this->resolveExistingUser($adUsers, $user, $dn);

        if ($existingUser) {
            $guid = (string)($existingUser['objectGUID'] ?? $guid);
            if ($guid === '' && !empty($existingUser['dn'])) {
                $guid = (string)($this->ldapAdapter->fetchGuidByDn((string)$existingUser['dn']) ?? '');
            }

            // Link an existing AD user before deciding whether attributes need an update.
            if ($guid !== '' && (string)($user['ad_object_guid'] ?? '') !== $guid) {
                $this->updateUserAdInfo($user['id'], (string)($existingUser['dn'] ?? $dn), $guid);
            }

            // 기존 사용자 업데이트
            if ($this->needsUpdate($user, $existingUser, $dn)) {
                if ($this->updateUser($dn, $user, $existingUser)) {
                    $this->updateUserAdInfo($user['id'], $dn, $guid);
                    $this->recordUserHistory($user, 'updated', $guid, $existingUser['dn'] ?? null, $dn);
                    return 'updated';
                }
                return 'failed';
            }
        } else {
            // 새 사용자 생성
            if ($this->createUser($dn, $user)) {
                $guid = $this->ldapAdapter->fetchGuidByDn($dn);
                if ($guid) {
                    $this->updateUserAdInfo($user['id'], $dn, $guid);
                }
                $this->recordUserHistory($user, 'created', $guid ?? '', null, $dn);
                return 'created';
            }
            return 'failed';
        }

        return 'unchanged';
    }

    private function resolveExistingUser(array $adUsers, array $user, string $expectedDn): ?array
    {
        $guid = (string)($user['ad_object_guid'] ?? '');
        if ($guid !== '') {
            $existingUser = $this->findUserByGuid($adUsers, $guid);
            if ($existingUser !== null) {
                return $existingUser;
            }

            $dn = $this->ldapAdapter->fetchDnByGuid($guid);
            if ($dn !== null) {
                return $this->loadUserEntry($dn, $guid);
            }
        }

        foreach ([$expectedDn, (string)($user['ad_dn'] ?? '')] as $candidateDn) {
            if ($candidateDn === '') {
                continue;
            }

            $entry = $this->loadUserEntry($candidateDn);
            if ($entry !== null) {
                return $entry;
            }
        }

        $samAccountName = (string)($user['employee_id'] ?? '');
        $dnBySam = $this->ldapAdapter->fetchUserDnBySamAccountName($samAccountName);
        if ($dnBySam !== null) {
            return $this->loadUserEntry($dnBySam);
        }

        return null;
    }

    private function loadUserEntry(string $dn, string $guid = ''): ?array
    {
        $entry = $this->ldapAdapter->fetchEntry($dn, [
            'objectGUID',
            'mail',
            'displayName',
            'department',
            'title',
            'userPrincipalName',
            'cn',
            'samAccountName',
        ]);

        if ($entry === null) {
            return null;
        }

        $entry['dn'] = $entry['dn'] ?? $dn;
        if (empty($entry['objectGUID'])) {
            $entry['objectGUID'] = $guid !== '' ? $guid : $this->ldapAdapter->fetchGuidByDn($dn);
        }

        return $entry;
    }

    /**
     * 사용자 생성
     */
    private function createUser(string $dn, array $user): bool
    {
        $password = $this->generatePassword($user);

        $mail = $this->resolveMailAddress($user);
        $attributes = [
            'samAccountName' => $user['employee_id'],
            'userPrincipalName' => $mail,
            'mail' => $mail,
            'displayName' => $user['name'],
            'department' => $user['department_name'] ?? '',
            'title' => $user['position'] ?? '',
            'unicodePwd' => $this->encodePassword($password),
        ];

        return $this->ldapAdapter->createUser($dn, $attributes);
    }

    /**
     * 사용자 업데이트
     */
    private function updateUser(string $newDn, array $user, array $existingUser): bool
    {
        $oldDn = $existingUser['dn'];

        $mail = $this->resolveMailAddress($user);
        $attributes = [
            'userPrincipalName' => $mail,
            'mail' => $mail,
            'displayName' => $user['name'],
            'department' => $user['department_name'] ?? '',
            'title' => $user['position'] ?? '',
        ];

        $expectedSam = (string)($user['employee_id'] ?? '');
        $currentSam = (string)($existingUser['samAccountName'] ?? $existingUser['samaccountname'] ?? '');
        if ($expectedSam !== '' && strcasecmp($currentSam, $expectedSam) !== 0) {
            $attributes['samAccountName'] = $expectedSam;
        }

        if ($newDn === $oldDn) {
            return $this->ldapAdapter->updateEntry($oldDn, $attributes);
        }

        $newParentDn = $this->extractParentDn($newDn);
        $newRdn = $this->extractRdn($newDn);
        if (!$this->ldapAdapter->moveEntry($oldDn, $newParentDn, $newRdn)) {
            return false;
        }

        return $this->ldapAdapter->updateEntry($newDn, $attributes);
    }

    /**
     * 삭제된 사용자 처리
     */
    public function handleDeletedUsers(array $adUsers, ?array $dbDeletedUsers = null): array
    {
        $results = [
            'moved_to_tmp' => 0,
            'deleted' => 0,
            'errors' => []
        ];

        // DB에서 삭제된 사용자 조회
        $dbDeletedUsers = $dbDeletedUsers ?? $this->employeeRepository->fetchDeletedEmployees();
        $dbDeletedGuids = array_flip(array_filter(array_column($dbDeletedUsers, 'ad_object_guid')));

        foreach ($adUsers as $adUser) {
            $guid = $adUser['objectGUID'] ?? '';
            if ($guid === '') {
                continue;
            }

            // DB에서 삭제된 사용자인지 확인
            if (isset($dbDeletedGuids[$guid])) {
                try {
                    $result = $this->handleDeletedUser($adUser, $dbDeletedUsers);
                    if ($result === 'errors') {
                        $results['errors'][] = [
                            'guid' => $guid,
                            'error' => 'Deleted user handling failed'
                        ];
                    } else {
                        $results[$result]++;
                    }
                } catch (\Exception $e) {
                    $this->logger->error('Deleted user handling failed', [
                        'guid' => $guid,
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = [
                        'guid' => $guid,
                        'error' => $e->getMessage()
                    ];
                }
            }
        }

        return $results;
    }

    public function handleDeletedUsersPaged(int $ldapPageSize): array
    {
        $results = [
            'moved_to_tmp' => 0,
            'deleted' => 0,
            'errors' => []
        ];

        $baseDn = $this->config->get('ldap.base_dn');
        $cookie = null;
        $dbDeletedUsers = $this->employeeRepository->fetchDeletedEmployees();

        do {
            $page = $this->ldapAdapter->searchUsersFullPaged($baseDn, $ldapPageSize, $cookie);
            $pageResults = $this->handleDeletedUsers($page['entries'], $dbDeletedUsers);
            $results['moved_to_tmp'] += $pageResults['moved_to_tmp'];
            $results['deleted'] += $pageResults['deleted'];
            $results['errors'] = array_merge($results['errors'], $pageResults['errors']);
            $cookie = $page['cookie'];
        } while ($page['has_more']);

        return $results;
    }

    /**
     * 개별 삭제된 사용자 처리
     */
    private function handleDeletedUser(array $adUser, array $dbDeletedUsers): string
    {
        $guid = $adUser['objectGUID'];
        $dn = $adUser['dn'];

        // 해당 사용자의 DB 정보 조회
        $dbUser = $this->findUserByGuid($dbDeletedUsers, $guid);
        if (!$dbUser) {
            return 'errors';
        }

        $tmpOuDn = $this->config->get('ldap.tmp_users_ou');

        if ($this->isAlreadyInTmp($dn, (string)$tmpOuDn)) {
            if (empty($dbUser['tmp_moved_at'])) {
                $this->employeeRepository->markTmpMoved((int)$dbUser['id']);
            }
            return 'moved_to_tmp';
        }

        // 부서가 여전히 존재하는지 확인
        $departmentExists = $this->departmentExists($dbUser['department_id']);

        if ($departmentExists) {
            // 부서가 존재하면 tmp로 이동
            $newParentDn = $tmpOuDn;
            $newRdn = $this->generateTmpRdn($dn, $dbUser['id']);

            if ($this->ldapAdapter->moveEntry($dn, $newParentDn, $newRdn)) {
                $this->employeeRepository->markTmpMoved((int)$dbUser['id']);
                $this->recordUserHistory($dbUser, 'moved_to_tmp', $guid, $dn, $newRdn . ',' . $newParentDn);
                return 'moved_to_tmp';
            }
        } else {
            // 부서도 삭제되었으면 완전 삭제
            if ($this->ldapAdapter->deleteEntry($dn)) {
                $this->recordUserHistory($dbUser, 'deleted', $guid, $dn, null);
                return 'deleted';
            }
        }

        return 'errors';
    }

    /**
     * 부서 존재 여부 확인
     */
    private function departmentExists(int $departmentId): bool
    {
        $dept = $this->departmentRepository->findById($departmentId);
        return $dept && $dept['status'] === 'active';
    }

    /**
     * tmp OU용 RDN 생성
     */
    private function generateTmpRdn(string $originalDn, int $userId): string
    {
        $timestamp = date('Ymd_His');
        return "CN=DELETED_{$userId}_{$timestamp}";
    }

    /**
     * 사용자 DN 생성
     */
    private function buildUserDn(array $user, string $departmentDn): string
    {
        $cn = DnHelper::escapeRdnValue((string)($user['employee_id'] ?? ''));
        return "CN={$cn},{$departmentDn}";
    }

    private function resolveMailAddress(array $user): string
    {
        $email = trim((string)($user['email'] ?? ''));
        if ($email !== '') {
            return $email;
        }

        $employeeId = trim((string)($user['employee_id'] ?? 'user'));
        $domain = DnHelper::domainFromBaseDn((string)$this->config->get('ldap.base_dn', 'DC=company,DC=local'));

        return $employeeId . '@' . $domain;
    }

    /**
     * 부서 DN 조회
     */
    private function getDepartmentDn(int $departmentId): ?string
    {
        $dept = $this->departmentRepository->findById($departmentId);
        return $dept['ad_dn'] ?? null;
    }

    /**
     * 패스워드 생성
     */
    private function generatePassword(array $user): string
    {
        $length = max(12, (int)$this->config->get('password.length', 12));
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $special = '!@#$%^&*';
        $alphabet = $upper . $lower . $digits . $special;

        $chars = [
            $upper[random_int(0, strlen($upper) - 1)],
            $lower[random_int(0, strlen($lower) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $special[random_int(0, strlen($special) - 1)],
        ];

        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * LDAP용 패스워드 인코딩
     */
    private function encodePassword(string $password): string
    {
        return iconv('UTF-8', 'UTF-16LE', '"' . $password . '"');
    }

    /**
     * GUID로 사용자 찾기
     */
    private function findUserByGuid(array $users, string $guid): ?array
    {
        foreach ($users as $user) {
            $candidate = (string)($user['objectGUID'] ?? $user['ad_object_guid'] ?? '');
            if ($candidate !== '' && strcasecmp($candidate, $guid) === 0) {
                return $user;
            }
        }
        return null;
    }

    /**
     * 업데이트 필요 여부 확인
     */
    private function needsUpdate(array $dbUser, array $adUser, string $expectedDn): bool
    {
        $adDn = $adUser['dn'] ?? '';

        // DN 변경 확인
        if ($expectedDn !== $adDn) {
            return true;
        }

        // 속성 변경 확인
        $mail = $this->resolveMailAddress($dbUser);
        $checks = [
            'userPrincipalName' => $mail,
            'mail' => $mail,
            'displayName' => $dbUser['name'],
            'department' => $dbUser['department_name'] ?? '',
            'title' => $dbUser['position'] ?? '',
            'samAccountName' => $dbUser['employee_id'] ?? '',
        ];

        foreach ($checks as $attr => $expectedValue) {
            $actualValue = $adUser[$attr] ?? '';
            if (is_array($actualValue)) {
                $actualValue = $actualValue[0] ?? '';
            }
            if ((string)$actualValue !== (string)$expectedValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * DB의 사용자 AD 정보 업데이트
     */
    private function updateUserAdInfo(int $id, string $dn, string $guid): void
    {
        $this->employeeRepository->updateAdInfo($id, $dn, $guid);
    }

    private function ensureSyncHistoryAvailability(): void
    {
        if ($this->employeeRepository->syncHistoryTableAvailable()) {
            $this->syncHistoryAvailable = true;
            return;
        }

        $this->syncHistoryAvailable = false;
        $this->logger->error('employee_sync_histories table is missing; user sync history will not be recorded. Add the table from the README schema.');
    }

    private function recordUserHistory(array $user, string $action, string $guid, ?string $oldDn, ?string $newDn): void
    {
        if (!$this->syncHistoryAvailable) {
            return;
        }

        try {
            $this->employeeRepository->recordSyncHistory([
                'employee_id' => $user['id'] ?? null,
                'employee_no' => $user['employee_id'] ?? null,
                'action' => $action,
                'ad_object_guid' => $guid,
                'old_dn' => $oldDn,
                'new_dn' => $newDn,
                'details' => [
                    'name' => $user['name'] ?? null,
                    'department_id' => $user['department_id'] ?? null,
                    'department_name' => $user['department_name'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            $this->syncHistoryAvailable = false;
            $this->logger->error('Failed to record user sync history', [
                'employee_id' => $user['id'] ?? null,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * RDN 추출
     */
    private function extractRdn(string $dn): string
    {
        $parts = explode(',', $dn, 2);
        return $parts[0];
    }

    /**
     * 부모 DN 추출
     */
    private function extractParentDn(string $dn): string
    {
        $parts = explode(',', $dn, 2);
        return $parts[1];
    }

    private function isAlreadyInTmp(string $dn, string $tmpOuDn): bool
    {
        return $tmpOuDn !== '' && (strcasecmp($dn, $tmpOuDn) === 0 || str_ends_with(strtolower($dn), ',' . strtolower($tmpOuDn)));
    }
}
