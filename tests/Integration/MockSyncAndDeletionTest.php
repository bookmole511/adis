<?php

declare(strict_types=1);

namespace Adis\Tests\Integration;

use Adis\Adapters\MockLdapAdapter;
use Adis\Repositories\DepartmentRepository;
use Adis\Repositories\EmployeeRepository;
use Adis\Repositories\SyncLogRepository;
use Adis\Services\OuSyncService;
use Adis\Services\SyncOrchestrator;
use Adis\Tests\Support\DatabaseSnapshot;
use Adis\Tests\Support\TestRuntime;
use Adis\Utils\BatchProcessor;
use Adis\Utils\MemoryMonitor;
use PHPUnit\Framework\TestCase;

final class MockSyncAndDeletionTest extends TestCase
{
    private DatabaseSnapshot $snapshot;

    protected function setUp(): void
    {
        if (!TestRuntime::databaseAvailable()) {
            $this->markTestSkipped('Local MariaDB is not available');
        }

        $this->snapshot = new DatabaseSnapshot(TestRuntime::database());
        $this->snapshot->capture();
    }

    protected function tearDown(): void
    {
        if (isset($this->snapshot)) {
            $this->snapshot->restore();
        }
    }

    public function testMockSyncCreatesDepartmentsAndUsers(): void
    {
        $config = TestRuntime::projectConfig();
        $database = TestRuntime::database($config);
        $logger = TestRuntime::logger(TestRuntime::config([
            'logging' => ['file' => (string)$config->get('logging.file'), 'level' => 'ERROR'],
        ]));
        $memory = new MemoryMonitor();
        $ldap = new MockLdapAdapter($config, $logger, $database);
        $ldap->connectAndBind();

        $orchestrator = new SyncOrchestrator(
            $ldap,
            new DepartmentRepository($database),
            new EmployeeRepository($database),
            new SyncLogRepository($database),
            $config,
            $logger,
            new BatchProcessor((int)$config->get('sync.chunk_size', 50), $logger, $memory),
            $memory
        );

        $results = $orchestrator->run('mock');
        $this->assertGreaterThan(0, $results['departments']['total'] ?? 0);
        $this->assertGreaterThan(0, $results['users']['total'] ?? 0);
        $this->assertArrayHasKey('cleanup', $results);

        $departments = (new DepartmentRepository($database))->fetchActiveDepartments();
        $this->assertNotSame('', (string)($departments[0]['ad_dn'] ?? ''));
        $this->assertNotNull($ldap->fetchEntry((string)$departments[0]['ad_dn']));
    }

    public function testDeletedLeafDepartmentIsRemovedFromDirectory(): void
    {
        $config = TestRuntime::projectConfig();
        $database = TestRuntime::database($config);
        $logger = TestRuntime::logger(TestRuntime::config([
            'logging' => ['file' => (string)$config->get('logging.file'), 'level' => 'ERROR'],
        ]));
        $memory = new MemoryMonitor();
        $batch = new BatchProcessor((int)$config->get('sync.chunk_size', 50), $logger, $memory);
        $departmentRepository = new DepartmentRepository($database);
        $employeeRepository = new EmployeeRepository($database);

        $ldap = new MockLdapAdapter($config, $logger, $database);
        $ldap->connectAndBind();
        $ouSync = new OuSyncService(
            $ldap,
            $departmentRepository,
            $employeeRepository,
            $config,
            $logger,
            $batch,
            $memory
        );
        $ouSync->syncTree($departmentRepository->fetchActiveDepartments(), []);

        $parentId = (int)$departmentRepository->fetchActiveDepartments()[0]['id'];
        $pdo = $database->getConnection();
        $pdo->prepare("
            INSERT INTO departments (name, parent_id, status, created_at, updated_at)
            VALUES ('PHPUnitLeaf', ?, 'active', NOW(), NOW())
        ")->execute([$parentId]);
        $leafId = (int)$pdo->lastInsertId();

        $ouSync->syncTree($departmentRepository->fetchActiveDepartments(), []);
        $leaf = $departmentRepository->findById($leafId);
        $this->assertNotNull($leaf);
        $this->assertNotSame('', (string)($leaf['ad_dn'] ?? ''));
        $this->assertNotSame('', (string)($leaf['ad_object_guid'] ?? ''));

        $dn = (string)$leaf['ad_dn'];
        $this->assertNotNull($ldap->fetchEntry($dn));
        $departmentRepository->updateStatus($leafId, 'deleted');

        $results = $ouSync->handleDeletedDepartments([]);
        $this->assertSame([], $results['errors']);
        $this->assertGreaterThanOrEqual(1, $results['deleted']);
        $this->assertNull($ldap->fetchDnByGuid((string)$leaf['ad_object_guid']));
    }
}
