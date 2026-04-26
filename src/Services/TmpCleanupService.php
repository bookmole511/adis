<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Adapters\LdapAdapterInterface;
use Adis\Core\Config;
use Adis\Core\Logger;

final class TmpCleanupService
{
    public function __construct(
        private LdapAdapterInterface $ldapAdapter,
        private Config $config,
        private Logger $logger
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
                    if ($this->shouldDeleteTmpEntry($ou, $retentionDays)) {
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
                    if ($this->shouldDeleteTmpEntry($user, $retentionDays)) {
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
    private function shouldDeleteTmpEntry(array $entry, int $retentionDays): bool
    {
        $whenCreated = $entry['whenCreated'] ?? null;

        if (!$whenCreated) {
            // 생성일이 없으면 보존 기간이 지났다고 가정하고 삭제
            return true;
        }

        // LDAP 타임스탬프 파싱 (YYYYMMDDHHMMSS.0Z 형식)
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $whenCreated, $matches)) {
            $createdTime = mktime(
                (int)$matches[4], // hour
                (int)$matches[5], // minute
                (int)$matches[6], // second
                (int)$matches[2], // month
                (int)$matches[3], // day
                (int)$matches[1]  // year
            );

            $retentionSeconds = $retentionDays * 24 * 60 * 60;
            $currentTime = time();

            return ($currentTime - $createdTime) > $retentionSeconds;
        }

        // 타임스탬프 파싱 실패시 삭제
        return true;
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