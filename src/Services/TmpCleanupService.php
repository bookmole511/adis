<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Repositories\DepartmentRepository;
use Adis\Repositories\EmployeeRepository;

final class TmpCleanupService
{
    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private Config $config,
        private Logger $logger,
        private ?DepartmentRepository $departmentRepository = null,
        private ?EmployeeRepository $employeeRepository = null
    ) {}

    /**
     * 임시 데이터 정리
     */
    public function cleanup(): array
    {
        $results = [
            'tmp_departments_deleted' => 0,
            'tmp_users_deleted' => 0,
            'errors' => []
        ];

        try {
            // tmp 부서 정리
            $deptResults = $this->cleanupTmpDepartments();
            $results['tmp_departments_deleted'] = $deptResults['deleted'];
            $results['errors'] = array_merge($results['errors'], $deptResults['errors']);

            // tmp 사용자 정리
            $userResults = $this->cleanupTmpUsers();
            $results['tmp_users_deleted'] = $userResults['deleted'];
            $results['errors'] = array_merge($results['errors'], $userResults['errors']);

        } catch (\Exception $e) {
            $this->logger->error('Tmp cleanup failed', ['error' => $e->getMessage()]);
            $results['errors'][] = $e->getMessage();
        }

        $this->logger->info('Tmp cleanup completed', $results);

        return $results;
    }

    /**
     * tmp 부서 정리
     */
    private function cleanupTmpDepartments(): array
    {
        $results = ['deleted' => 0, 'errors' => []];

        $tmpOuDn = $this->config->get('ldap.tmp_departments_ou');
        $retentionDays = $this->config->get('sync.tmp_retention_days');

        try {
            // tmp OU의 모든 하위 OU 조회
            $ous = $this->ldapAdapter->searchOuFull($tmpOuDn);

            foreach ($ous as $ou) {
                try {
                    if ($this->isTmpContainer($ou['dn'] ?? '', $tmpOuDn)) {
                        continue;
                    }

                    if ($this->shouldDeleteTmpEntry($ou, $retentionDays, 'department')) {
                        if ($this->ldapAdapter->deleteEntry($ou['dn'])) {
                            $results['deleted']++;
                            $this->logger->info('Tmp department deleted', ['dn' => $ou['dn']]);
                        } else {
                            $results['errors'][] = "Failed to delete tmp department: {$ou['dn']}";
                        }
                    }
                } catch (\Exception $e) {
                    $this->logger->error('Tmp department cleanup error', [
                        'dn' => $ou['dn'],
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = "Error cleaning tmp department {$ou['dn']}: {$e->getMessage()}";
                }
            }

        } catch (\Exception $e) {
            $this->logger->error('Tmp departments search failed', ['error' => $e->getMessage()]);
            $results['errors'][] = $e->getMessage();
        }

        return $results;
    }

    /**
     * tmp 사용자 정리
     */
    private function cleanupTmpUsers(): array
    {
        $results = ['deleted' => 0, 'errors' => []];

        $tmpOuDn = $this->config->get('ldap.tmp_users_ou');
        $retentionDays = $this->config->get('sync.tmp_retention_days');

        try {
            // tmp OU의 모든 사용자 조회
            $users = $this->ldapAdapter->searchUsersFull($tmpOuDn);

            foreach ($users as $user) {
                try {
                    if ($this->isTmpContainer($user['dn'] ?? '', $tmpOuDn)) {
                        continue;
                    }

                    if ($this->shouldDeleteTmpEntry($user, $retentionDays, 'user')) {
                        if ($this->ldapAdapter->deleteEntry($user['dn'])) {
                            $results['deleted']++;
                            $this->logger->info('Tmp user deleted', ['dn' => $user['dn']]);
                        } else {
                            $results['errors'][] = "Failed to delete tmp user: {$user['dn']}";
                        }
                    }
                } catch (\Exception $e) {
                    $this->logger->error('Tmp user cleanup error', [
                        'dn' => $user['dn'],
                        'error' => $e->getMessage()
                    ]);
                    $results['errors'][] = "Error cleaning tmp user {$user['dn']}: {$e->getMessage()}";
                }
            }

        } catch (\Exception $e) {
            $this->logger->error('Tmp users search failed', ['error' => $e->getMessage()]);
            $results['errors'][] = $e->getMessage();
        }

        return $results;
    }

    /**
     * tmp 항목을 삭제할지 여부 결정
     */
    private function shouldDeleteTmpEntry(array $entry, int $retentionDays, string $type): bool
    {
        $movedAt = $this->resolveTmpMovedAt($entry, $type);
        if ($movedAt === null) {
            $this->logger->warning('Skipping tmp cleanup because move time is unknown', [
                'dn' => $entry['dn'] ?? '',
                'type' => $type,
            ]);
            return false;
        }

        $retentionSeconds = $retentionDays * 24 * 60 * 60;
        return (time() - $movedAt) > $retentionSeconds;
    }

    private function resolveTmpMovedAt(array $entry, string $type): ?int
    {
        $guid = (string)($entry['objectGUID'] ?? '');
        if ($guid !== '') {
            $record = $type === 'department'
                ? $this->departmentRepository?->findByGuid($guid)
                : $this->employeeRepository?->findByGuid($guid);

            $tmpMovedAt = $record['tmp_moved_at'] ?? null;
            if (is_string($tmpMovedAt) && $tmpMovedAt !== '') {
                $timestamp = strtotime($tmpMovedAt);
                if ($timestamp !== false) {
                    return $timestamp;
                }
            }
        }

        return $this->parseLdapTimestamp($entry['whenChanged'] ?? null);
    }

    private function parseLdapTimestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $value, $matches)) {
            $timestamp = gmmktime(
                (int)$matches[4],
                (int)$matches[5],
                (int)$matches[6],
                (int)$matches[2],
                (int)$matches[3],
                (int)$matches[1]
            );

            return $timestamp !== false ? $timestamp : null;
        }

        return null;
    }

    private function isTmpContainer(string $dn, string $tmpOuDn): bool
    {
        return strcasecmp($dn, $tmpOuDn) === 0;
    }

    /**
     * tmp OU 존재 확인 및 생성
     */
    public function ensureTmpContainers(): void
    {
        $tmpDeptOu = $this->config->get('ldap.tmp_departments_ou');
        $tmpUserOu = $this->config->get('ldap.tmp_users_ou');
        $baseDn = $this->config->get('ldap.base_dn');

        // tmp-departments OU 생성
        $deptOuName = $this->extractOuName($tmpDeptOu);
        $deptOuDn = "OU={$deptOuName},{$baseDn}";

        if (!$this->ouExists($deptOuDn)) {
            $this->ldapAdapter->createOu($deptOuDn, [
                'description' => 'Temporary container for deleted departments'
            ]);
            $this->logger->info('Tmp departments OU created', ['dn' => $deptOuDn]);
        }

        // tmp-users OU 생성
        $userOuName = $this->extractOuName($tmpUserOu);
        $userOuDn = "OU={$userOuName},{$baseDn}";

        if (!$this->ouExists($userOuDn)) {
            $this->ldapAdapter->createOu($userOuDn, [
                'description' => 'Temporary container for deleted users'
            ]);
            $this->logger->info('Tmp users OU created', ['dn' => $userOuDn]);
        }
    }

    /**
     * OU 존재 여부 확인
     */
    private function ouExists(string $dn): bool
    {
        try {
            $ous = $this->ldapAdapter->searchOuBasic($dn);
            return count($ous) > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * DN에서 OU 이름 추출
     */
    private function extractOuName(string $dn): string
    {
        if (preg_match('/^OU=([^,]+)/i', $dn, $matches)) {
            return $matches[1];
        }
        return '';
    }
}
