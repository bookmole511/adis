<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Repositories\DepartmentRepository;
use Adis\Repositories\EmployeeRepository;
use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Utils\BatchProcessor;
use Adis\Utils\MemoryMonitor;

final class OuSyncService
{
    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private DepartmentRepository $departmentRepository,
        private EmployeeRepository $employeeRepository,
        private Config $config,
        private Logger $logger,
        private BatchProcessor $batchProcessor,
        private MemoryMonitor $memoryMonitor
    ) {}

    /**
     * 부서 트리 동기화
     */
    public function syncTree(array $dbDepartments, array $adDepartments): array
    {
        $results = [
            'created' => 0,
            'updated' => 0,
            'moved_to_tmp' => 0,
            'unchanged' => 0,
            'failed' => 0,
            'errors' => []
        ];

        $this->memoryMonitor->getCurrentUsage();

        // 트리 구축. 순환 참조가 있으면 build()가 예외를 던진다.
        $treeBuilder = new OuTreeBuilder($this->logger, $this->config->get('ldap.base_dn'));
        $tree = $treeBuilder->build($dbDepartments);
        $treeErrors = $treeBuilder->validateTree($tree);
        if ($treeErrors !== []) {
            throw new \RuntimeException('Department tree is invalid: ' . implode('; ', $treeErrors));
        }
        $flattened = $treeBuilder->flattenTree($tree);

        // 배치 처리로 생성/업데이트
        $this->batchProcessor->processInChunks($flattened, function($chunk) use (&$results, $adDepartments) {
            foreach ($chunk as $dept) {
                try {
                    $result = $this->syncDepartment($dept, $adDepartments);
                    if ($result === 'failed') {
                        $results['failed']++;
                        $results['errors'][] = [
                            'department_id' => $dept['id'],
                            'error' => 'Department sync action failed'
                        ];
                    } elseif ($result === 'unchanged') {
                        $results['unchanged']++;
                    } else {
                        $results[$result]++;
                    }
                } catch (\Exception $e) {
                    $this->logger->error('Department sync failed', [
                        'department_id' => $dept['id'],
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = [
                        'department_id' => $dept['id'],
                        'error' => $e->getMessage()
                    ];
                }
            }
        });

        // 삭제된 부서 처리
        $deletedResults = $this->handleDeletedDepartments($adDepartments);
        $results = array_merge($results, $deletedResults);

        $this->logger->info('Department sync completed', $results);

        return $results;
    }

    /**
     * 개별 부서 동기화
     */
    private function syncDepartment(array $dept, array $adDepartments): string
    {
        $dn = $dept['computed_dn'];
        $guid = (string)($dept['ad_object_guid'] ?? '');
        $existingDept = $this->resolveExistingDepartment($adDepartments, $dept);

        if ($existingDept) {
            $guid = (string)($existingDept['objectGUID'] ?? $guid);
            if ($guid === '' && !empty($existingDept['dn'])) {
                $guid = (string)($this->ldapAdapter->fetchGuidByDn((string)$existingDept['dn']) ?? '');
            }

            // Link an existing AD OU before deciding whether attributes need an update.
            if ($guid !== '' && (string)($dept['ad_object_guid'] ?? '') !== $guid) {
                $this->updateDepartmentAdInfo($dept['id'], (string)($existingDept['dn'] ?? $dn), $guid);
            }

            // 기존 부서 업데이트
            if ($this->needsUpdate($dept, $existingDept)) {
                if ($this->updateDepartment($dn, $dept, $existingDept['dn'])) {
                    $this->updateDepartmentAdInfo($dept['id'], $dn, $guid);
                    return 'updated';
                }
                return 'failed';
            }
        } else {
            // 새 부서 생성
            if ($this->createDepartment($dn, $dept)) {
                $guid = $this->ldapAdapter->fetchGuidByDn($dn);
                if ($guid) {
                    $this->updateDepartmentAdInfo($dept['id'], $dn, $guid);
                }
                return 'created';
            }
            return 'failed';
        }

        return 'unchanged';
    }

    private function resolveExistingDepartment(array $adDepartments, array $dept): ?array
    {
        $guid = (string)($dept['ad_object_guid'] ?? '');
        if ($guid !== '') {
            $existingDept = $this->findDepartmentByGuid($adDepartments, $guid);
            if ($existingDept !== null) {
                return $existingDept;
            }

            $dn = $this->ldapAdapter->fetchDnByGuid($guid);
            if ($dn !== null) {
                return [
                    'dn' => $dn,
                    'objectGUID' => $guid,
                ];
            }
        }

        foreach ([(string)($dept['computed_dn'] ?? ''), (string)($dept['ad_dn'] ?? '')] as $candidateDn) {
            if ($candidateDn === '') {
                continue;
            }

            $entry = $this->ldapAdapter->fetchEntry($candidateDn, ['objectGUID', 'ou', 'description']);
            if ($entry === null) {
                continue;
            }

            $entry['dn'] = $entry['dn'] ?? $candidateDn;
            if (empty($entry['objectGUID'])) {
                $entry['objectGUID'] = $this->ldapAdapter->fetchGuidByDn($candidateDn);
            }

            return $entry;
        }

        return null;
    }

    /**
     * 부서 생성
     */
    private function createDepartment(string $dn, array $dept): bool
    {
        $attributes = [
            'description' => $dept['name'] ?? '',
        ];

        return $this->ldapAdapter->createOu($dn, $attributes);
    }

    /**
     * 부서 업데이트
     */
    private function updateDepartment(string $newDn, array $dept, string $oldDn): bool
    {
        if ($newDn === $oldDn) {
            // DN 변경 없음 - 속성만 업데이트
            $attributes = [
                'description' => $dept['name'] ?? '',
            ];
            return $this->ldapAdapter->updateEntry($oldDn, $attributes);
        } else {
            // DN 변경 - 이름 변경으로 처리
            $newRdn = $this->extractRdn($newDn);
            if (!$this->ldapAdapter->renameEntry($oldDn, $newRdn)) {
                return false;
            }

            // LDAP/AD rename updates child DNs; keep DB ad_dn values in sync,
            // including nested departments and users.
            $this->rewriteStoredDns($oldDn, $newDn);
            $this->refreshAdDnsUnder($newDn);
            return true;
        }
    }

    /**
     * 삭제된 부서 처리
     */
    public function handleDeletedDepartments(array $adDepartments): array
    {
        $results = [
            'moved_to_tmp' => 0,
            'deleted' => 0,
            'errors' => []
        ];

        // Resolve deleted departments from DB GUIDs. Normal mode does not load every AD OU.
        $dbDeletedDepts = $this->departmentRepository->fetchDeletedDepartments();
        $pending = [];

        foreach ($dbDeletedDepts as $dbDept) {
            $guid = (string)($dbDept['ad_object_guid'] ?? '');
            if ($guid === '') {
                continue;
            }

            $adDept = $this->findDepartmentByGuid($adDepartments, $guid);
            if ($adDept === null) {
                $dn = $this->ldapAdapter->fetchDnByGuid($guid);
                if ($dn === null) {
                    continue;
                }
                $adDept = [
                    'dn' => $dn,
                    'objectGUID' => $guid,
                ];
            }

            $pending[] = [
                'db' => $dbDept,
                'ad' => $adDept,
            ];
        }

        // Parents first so remaining children can be moved to tmp before a child
        // department is processed on its own.
        usort($pending, function (array $left, array $right): int {
            return substr_count((string)($left['ad']['dn'] ?? ''), ',')
                <=> substr_count((string)($right['ad']['dn'] ?? ''), ',');
        });

        foreach ($pending as $item) {
            $guid = (string)($item['ad']['objectGUID'] ?? $item['db']['ad_object_guid'] ?? '');
            try {
                $result = $this->handleDeletedDepartment($item['ad'], $dbDeletedDepts);
                if ($result === 'errors') {
                    $results['errors'][] = [
                        'guid' => $guid,
                        'error' => 'Deleted department handling failed'
                    ];
                } else {
                    $results[$result]++;
                }
            } catch (\Exception $e) {
                $this->logger->error('Deleted department handling failed', [
                    'guid' => $guid,
                    'error' => $e->getMessage()
                ]);
                $results['errors'][] = [
                    'guid' => $guid,
                    'error' => $e->getMessage()
                ];
            }
        }

        return $results;
    }

    /**
     * 개별 삭제된 부서 처리
     */
    private function handleDeletedDepartment(array $adDept, array $dbDeletedDepts): string
    {
        $guid = $adDept['objectGUID'];
        $dn = $this->ldapAdapter->fetchDnByGuid((string)$guid) ?? (string)($adDept['dn'] ?? '');
        if ($dn === '') {
            return 'deleted';
        }

        // 해당 부서의 DB 정보 조회
        $dbDept = $this->findDepartmentByGuid($dbDeletedDepts, $guid);
        if (!$dbDept) {
            return 'errors';
        }

        $tmpOuDn = $this->config->get('ldap.tmp_departments_ou');

        if ($this->isAlreadyInTmp($dn, (string)$tmpOuDn)) {
            if (empty($dbDept['tmp_moved_at'])) {
                $this->departmentRepository->markTmpMoved((int)$dbDept['id']);
            }
            return 'moved_to_tmp';
        }

        // Keep remaining children and users, then delete the department OU.
        if (!$this->relocateChildDepartmentsToTmp($dn)) {
            return 'errors';
        }

        if (!$this->relocateUsersToTmp($dn)) {
            return 'errors';
        }

        if ($this->ldapAdapter->deleteEntry($dn)) {
            return 'deleted';
        }

        return 'errors';
    }

    /**
     * Move remaining child departments into the tmp departments OU.
     */
    private function relocateChildDepartmentsToTmp(string $dn): bool
    {
        $tmpOuDn = (string)$this->config->get('ldap.tmp_departments_ou');
        if ($tmpOuDn === '') {
            return false;
        }

        foreach ($this->findDirectChildOus($dn) as $childOu) {
            $childDn = (string)($childOu['dn'] ?? '');
            if ($childDn === '') {
                continue;
            }

            $newRdn = $this->extractRdn($childDn);
            if (!$this->ldapAdapter->moveEntry($childDn, $tmpOuDn, $newRdn)) {
                $this->logger->error('Failed to move child department to tmp', [
                    'dn' => $childDn,
                    'tmp_ou' => $tmpOuDn,
                ]);
                return false;
            }

            $newChildDn = $newRdn . ',' . $tmpOuDn;
            $this->rewriteStoredDns($childDn, $newChildDn);
            $this->refreshAdDnsUnder($newChildDn);
            $this->markDepartmentTreeTmpMoved($newChildDn);
            $this->logger->info('Child department moved to tmp', [
                'oldDn' => $childDn,
                'newDn' => $newChildDn,
            ]);
        }

        return true;
    }

    /**
     * Move remaining users in the department into the tmp users OU.
     */
    private function relocateUsersToTmp(string $dn): bool
    {
        $tmpOuDn = (string)$this->config->get('ldap.tmp_users_ou');
        if ($tmpOuDn === '') {
            return false;
        }

        foreach ($this->ldapAdapter->searchUsersBasic($dn) as $user) {
            $userDn = (string)($user['dn'] ?? '');
            if ($userDn === '' || $this->isAlreadyInTmp($userDn, $tmpOuDn)) {
                continue;
            }

            $guid = (string)($user['objectGUID'] ?? '');
            $dbUser = $guid !== '' ? $this->employeeRepository->findByGuid($guid) : null;
            $newRdn = $this->generateTmpUserRdn($userDn, $dbUser['id'] ?? null);
            if (!$this->ldapAdapter->moveEntry($userDn, $tmpOuDn, $newRdn)) {
                $this->logger->error('Failed to move department user to tmp', [
                    'dn' => $userDn,
                    'tmp_ou' => $tmpOuDn,
                ]);
                return false;
            }

            $newUserDn = $newRdn . ',' . $tmpOuDn;
            if ($dbUser) {
                $this->employeeRepository->updateAdInfo((int)$dbUser['id'], $newUserDn, $guid);
                $this->employeeRepository->markTmpMoved((int)$dbUser['id']);
            }

            $this->logger->info('Department user moved to tmp', [
                'oldDn' => $userDn,
                'newDn' => $newUserDn,
            ]);
        }

        return true;
    }

    /**
     * Direct child OUs only. searchOuBasic is subtree-scoped and includes the base OU.
     */
    private function findDirectChildOus(string $dn): array
    {
        $children = [];
        foreach ($this->ldapAdapter->searchOuBasic($dn) as $ou) {
            $ouDn = (string)($ou['dn'] ?? '');
            if ($ouDn === '' || strcasecmp($ouDn, $dn) === 0) {
                continue;
            }

            if (strcasecmp($this->extractParentDn($ouDn), $dn) === 0) {
                $children[] = $ou;
            }
        }

        return $children;
    }

    private function markDepartmentTreeTmpMoved(string $dn): void
    {
        foreach ($this->ldapAdapter->searchOuBasic($dn) as $ou) {
            $guid = (string)($ou['objectGUID'] ?? '');
            if ($guid === '') {
                continue;
            }

            $dept = $this->departmentRepository->findByGuid($guid);
            if ($dept && empty($dept['tmp_moved_at'])) {
                $this->departmentRepository->markTmpMoved((int)$dept['id']);
            }
        }

        foreach ($this->ldapAdapter->searchUsersBasic($dn) as $user) {
            $guid = (string)($user['objectGUID'] ?? '');
            if ($guid === '') {
                continue;
            }

            $employee = $this->employeeRepository->findByGuid($guid);
            if ($employee && empty($employee['tmp_moved_at'])) {
                $this->employeeRepository->markTmpMoved((int)$employee['id']);
            }
        }
    }

    /**
     * Rewrite stored department and user DNs after an OU DN change.
     */
    private function rewriteStoredDns(string $oldDn, string $newDn): void
    {
        if ($oldDn === '' || $newDn === '' || strcasecmp($oldDn, $newDn) === 0) {
            return;
        }

        foreach ($this->departmentRepository->fetchAllDepartments() as $dept) {
            $currentDn = (string)($dept['ad_dn'] ?? '');
            $rewritten = $this->replaceDnSuffix($currentDn, $oldDn, $newDn);
            $guid = (string)($dept['ad_object_guid'] ?? '');
            if ($rewritten !== null && $guid !== '') {
                $this->departmentRepository->updateAdInfo((int)$dept['id'], $rewritten, $guid);
            }
        }

        foreach ($this->employeeRepository->fetchAllEmployees() as $employee) {
            $currentDn = (string)($employee['ad_dn'] ?? '');
            $rewritten = $this->replaceDnSuffix($currentDn, $oldDn, $newDn);
            $guid = (string)($employee['ad_object_guid'] ?? '');
            if ($rewritten !== null && $guid !== '') {
                $this->employeeRepository->updateAdInfo((int)$employee['id'], $rewritten, $guid);
            }
        }
    }

    /**
     * Refresh DB DNs from the directory after LDAP has updated a subtree.
     */
    private function refreshAdDnsUnder(string $baseDn): void
    {
        foreach ($this->ldapAdapter->searchOuBasic($baseDn) as $ou) {
            $guid = (string)($ou['objectGUID'] ?? '');
            $dn = (string)($ou['dn'] ?? '');
            if ($guid === '' || $dn === '') {
                continue;
            }

            $dept = $this->departmentRepository->findByGuid($guid);
            if ($dept) {
                $this->departmentRepository->updateAdInfo((int)$dept['id'], $dn, $guid);
            }
        }

        foreach ($this->ldapAdapter->searchUsersBasic($baseDn) as $user) {
            $guid = (string)($user['objectGUID'] ?? '');
            $dn = (string)($user['dn'] ?? '');
            if ($guid === '' || $dn === '') {
                continue;
            }

            $employee = $this->employeeRepository->findByGuid($guid);
            if ($employee) {
                $this->employeeRepository->updateAdInfo((int)$employee['id'], $dn, $guid);
            }
        }
    }

    private function replaceDnSuffix(string $dn, string $oldSuffix, string $newSuffix): ?string
    {
        if ($dn === '' || $oldSuffix === '') {
            return null;
        }

        if (strcasecmp($dn, $oldSuffix) === 0) {
            return $newSuffix;
        }

        $oldTail = ',' . $oldSuffix;
        if (strlen($dn) > strlen($oldTail) && strcasecmp(substr($dn, -strlen($oldTail)), $oldTail) === 0) {
            return substr($dn, 0, -strlen($oldSuffix)) . $newSuffix;
        }

        return null;
    }

    /**
     * tmp OU용 사용자 RDN 생성
     */
    private function generateTmpUserRdn(string $originalDn, mixed $userId): string
    {
        $timestamp = date('Ymd_His');
        if ($userId !== null && $userId !== '') {
            return "CN=DELETED_{$userId}_{$timestamp}";
        }

        $fallback = preg_replace('/[^A-Za-z0-9]/', '', $this->extractRdn($originalDn)) ?: 'USER';
        return "CN=DELETED_{$fallback}_{$timestamp}";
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
        return $parts[1] ?? '';
    }

    private function isAlreadyInTmp(string $dn, string $tmpOuDn): bool
    {
        return $tmpOuDn !== '' && (strcasecmp($dn, $tmpOuDn) === 0 || str_ends_with(strtolower($dn), ',' . strtolower($tmpOuDn)));
    }

    /**
     * GUID로 부서 찾기
     */
    private function findDepartmentByGuid(array $departments, string $guid): ?array
    {
        foreach ($departments as $dept) {
            if (($dept['ad_object_guid'] ?? $dept['objectGUID'] ?? '') === $guid) {
                return $dept;
            }
        }
        return null;
    }

    /**
     * 업데이트 필요 여부 확인
     */
    private function needsUpdate(array $dbDept, array $adDept): bool
    {
        $dbDn = $dbDept['computed_dn'] ?? $dbDept['ad_dn'] ?? '';
        $adDn = $adDept['dn'] ?? '';

        return $dbDn !== $adDn;
    }

    /**
     * DB의 부서 AD 정보 업데이트
     */
    private function updateDepartmentAdInfo(int $id, string $dn, string $guid): void
    {
        $this->departmentRepository->updateAdInfo($id, $dn, $guid);
    }
}
