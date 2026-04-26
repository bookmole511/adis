<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Repositories\DepartmentRepository;
use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Utils\BatchProcessor;
use Adis\Utils\MemoryMonitor;

final class OuSyncService
{
    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private DepartmentRepository $departmentRepository,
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

        // 트리 구축
        $treeBuilder = new OuTreeBuilder($this->logger, $this->config->get('ldap.base_dn'));
        $tree = $treeBuilder->build($dbDepartments);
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
        $guid = $dept['ad_object_guid'] ?? '';
        $existingDept = $this->resolveExistingDepartment($adDepartments, $guid);

        if ($existingDept) {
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

    private function resolveExistingDepartment(array $adDepartments, string $guid): ?array
    {
        if ($guid === '') {
            return null;
        }

        $existingDept = $this->findDepartmentByGuid($adDepartments, $guid);
        if ($existingDept !== null) {
            return $existingDept;
        }

        $dn = $this->ldapAdapter->fetchDnByGuid($guid);
        if ($dn === null) {
            return null;
        }

        return [
            'dn' => $dn,
            'objectGUID' => $guid,
        ];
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
            return $this->ldapAdapter->renameEntry($oldDn, $newRdn);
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

        // DB에서 삭제된 부서 조회
        $dbDeletedDepts = $this->departmentRepository->fetchDeletedDepartments();
        $dbDeletedGuids = array_flip(array_filter(array_column($dbDeletedDepts, 'ad_object_guid')));

        foreach ($adDepartments as $adDept) {
            $guid = $adDept['objectGUID'];

            // DB에서 삭제된 부서인지 확인
            if (isset($dbDeletedGuids[$guid])) {
                try {
                    $result = $this->handleDeletedDepartment($adDept, $dbDeletedDepts);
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
        }

        return $results;
    }

    /**
     * 개별 삭제된 부서 처리
     */
    private function handleDeletedDepartment(array $adDept, array $dbDeletedDepts): string
    {
        $guid = $adDept['objectGUID'];
        $dn = $adDept['dn'];

        // 해당 부서의 DB 정보 조회
        $dbDept = $this->findDepartmentByGuid($dbDeletedDepts, $guid);
        if (!$dbDept) {
            return 'errors';
        }

        $tmpOuDn = $this->config->get('ldap.tmp_departments_ou');

        // 하위 항목 확인
        $hasChildren = $this->hasChildren($dn);

        if ($hasChildren) {
            // 하위 항목이 있으면 tmp로 이동
            $newParentDn = $tmpOuDn;
            $newRdn = $this->generateTmpRdn($dn, $dbDept['id']);

            if ($this->ldapAdapter->moveEntry($dn, $newParentDn, $newRdn)) {
                return 'moved_to_tmp';
            }
        } else {
            // 하위 항목이 없으면 완전 삭제
            if ($this->ldapAdapter->deleteEntry($dn)) {
                return 'deleted';
            }
        }

        return 'errors';
    }

    /**
     * 부서에 하위 항목이 있는지 확인
     */
    private function hasChildren(string $dn): bool
    {
        // 간단한 확인: OU 검색으로 하위 OU가 있는지 확인
        $ous = $this->ldapAdapter->searchOuBasic($dn);
        return count($ous) > 0;
    }

    /**
     * tmp OU용 RDN 생성
     */
    private function generateTmpRdn(string $originalDn, int $departmentId): string
    {
        $timestamp = date('Ymd_His');
        return "OU=DELETED_{$departmentId}_{$timestamp}";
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
