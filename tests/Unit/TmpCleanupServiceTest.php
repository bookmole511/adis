<?php

declare(strict_types=1);

namespace Adis\Tests\Unit;

use Adis\Adapters\MockLdapAdapter;
use Adis\Services\TmpCleanupService;
use Adis\Tests\Support\TestRuntime;
use PHPUnit\Framework\TestCase;

final class TmpCleanupServiceTest extends TestCase
{
    public function testDeletesExpiredTmpEntriesAndKeepsRecentOnes(): void
    {
        $config = TestRuntime::config();
        $logger = TestRuntime::logger($config);
        $ldap = new MockLdapAdapter($config, $logger);
        $ldap->connectAndBind();

        $tmpDeptOu = (string)$config->get('ldap.tmp_departments_ou');
        $tmpUserOu = (string)$config->get('ldap.tmp_users_ou');
        $ldap->createOu($tmpDeptOu, ['description' => 'tmp departments']);
        $ldap->createOu($tmpUserOu, ['description' => 'tmp users']);

        $expired = gmdate('YmdHis', time() - (8 * 24 * 60 * 60)) . '.0Z';
        $recent = gmdate('YmdHis', time() - (2 * 24 * 60 * 60)) . '.0Z';

        $expiredOu = 'OU=OldDept,' . $tmpDeptOu;
        $recentOu = 'OU=NewDept,' . $tmpDeptOu;
        $expiredUser = 'CN=OLDUSER,' . $tmpUserOu;
        $recentUser = 'CN=NEWUSER,' . $tmpUserOu;

        $ldap->createOu($expiredOu);
        $ldap->createOu($recentOu);
        $ldap->createUser($expiredUser, ['samAccountName' => 'OLDUSER']);
        $ldap->createUser($recentUser, ['samAccountName' => 'NEWUSER']);
        $this->setMockWhenChanged($ldap, $expiredOu, $expired);
        $this->setMockWhenChanged($ldap, $recentOu, $recent);
        $this->setMockWhenChanged($ldap, $expiredUser, $expired);
        $this->setMockWhenChanged($ldap, $recentUser, $recent);

        $cleanup = new TmpCleanupService($ldap, $config, $logger);
        $results = $cleanup->cleanup();

        $this->assertSame(1, $results['tmp_departments_deleted']);
        $this->assertSame(1, $results['tmp_users_deleted']);
        $this->assertNull($ldap->fetchEntry($expiredOu));
        $this->assertNotNull($ldap->fetchEntry($recentOu));
        $this->assertNull($ldap->fetchEntry($expiredUser));
        $this->assertNotNull($ldap->fetchEntry($recentUser));
        $this->assertNotNull($ldap->fetchEntry($tmpDeptOu));
        $this->assertNotNull($ldap->fetchEntry($tmpUserOu));
    }

    public function testEnsureTmpContainersCreatesMissingOus(): void
    {
        $config = TestRuntime::config();
        $logger = TestRuntime::logger($config);
        $ldap = new MockLdapAdapter($config, $logger);
        $ldap->connectAndBind();

        $cleanup = new TmpCleanupService($ldap, $config, $logger);
        $cleanup->ensureTmpContainers();

        $this->assertNotNull($ldap->fetchEntry((string)$config->get('ldap.tmp_departments_ou')));
        $this->assertNotNull($ldap->fetchEntry((string)$config->get('ldap.tmp_users_ou')));
    }

    private function setMockWhenChanged(MockLdapAdapter $ldap, string $dn, string $whenChanged): void
    {
        $property = new \ReflectionProperty(MockLdapAdapter::class, 'entries');
        $entries = $property->getValue($ldap);
        foreach ($entries as &$entry) {
            if (($entry['dn'] ?? null) === $dn) {
                $entry['whenChanged'] = $whenChanged;
            }
        }
        unset($entry);
        $property->setValue($ldap, $entries);
    }
}
