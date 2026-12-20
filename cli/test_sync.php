<?php

declare(strict_types=1);

$config = require_once __DIR__ . '/../config/config.php';

echo "ADIS - Test Sync with Mock Data\n\n";

$logger = null;

try {
    // 의존성 주입
    $database = new Adis\Core\Database($config);
    $logger = new Adis\Core\Logger($config, true);
    $memoryMonitor = new Adis\Utils\MemoryMonitor();

    // Mock LDAP 어댑터 사용
    $ldapAdapter = new Adis\Adapters\MockLdapAdapter($config, $logger, $database);
    $logger->info('Using Mock LDAP Adapter for testing');

    // 연결
    $ldapAdapter->connectAndBind();

    // 리포지토리
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);
    $syncLogRepository = new Adis\Repositories\SyncLogRepository($database);

    // 배치 프로세서
    $batchProcessor = new Adis\Utils\BatchProcessor(
        $config->get('sync.chunk_size'),
        $logger,
        $memoryMonitor
    );

    // 테스트 데이터 생성
    echo "Creating test data...\n";
    createTestData($database);

    // 오케스트레이터 실행 (정합성 모드)
    $orchestrator = new Adis\Services\SyncOrchestrator(
        $ldapAdapter,
        $departmentRepository,
        $employeeRepository,
        $syncLogRepository,
        $config,
        $logger,
        $batchProcessor,
        $memoryMonitor
    );

    $results = $orchestrator->run('consistency');

    // 결과 출력
    echo "\n=== Test Sync Results ===\n";
    echo "Duration: {$results['performance']['duration_seconds']} seconds\n";
    echo "Peak Memory: {$results['performance']['peak_memory_mb']} MB\n\n";

    echo "Departments:\n";
    echo "  Total: {$results['departments']['total']}\n";
    echo "  Created: " . ($results['departments']['created'] ?? 0) . "\n";
    echo "  Updated: " . ($results['departments']['updated'] ?? 0) . "\n\n";

    echo "Users:\n";
    echo "  Total: {$results['users']['total']}\n";
    echo "  Created: " . ($results['users']['created'] ?? 0) . "\n";
    echo "  Updated: " . ($results['users']['updated'] ?? 0) . "\n\n";

    if (isset($results['cleanup'])) {
        echo "Cleanup:\n";
        echo "  Tmp departments deleted: {$results['cleanup']['tmp_departments_deleted']}\n";
        echo "  Tmp users deleted: {$results['cleanup']['tmp_users_deleted']}\n\n";
    }

    echo "Test completed successfully!\n";

} catch (Exception $e) {
    echo "\nERROR: " . $e->getMessage() . "\n";
    if ($logger instanceof Adis\Core\Logger) {
        $logger->error('Test sync failed', ['error' => $e->getMessage()]);
    }
    exit(1);
} finally {
    // 연결 해제
    if (isset($ldapAdapter)) {
        $ldapAdapter->disconnect();
    }
}

/**
 * 테스트 데이터 생성
 */
function createTestData(Adis\Core\Database $database): void
{
    $pdo = $database->getConnection();

    // 기존 데이터 정리
    $pdo->exec("DELETE FROM sync_logs");
    $pdo->exec("DELETE FROM employees");
    $pdo->exec("DELETE FROM departments");

    // 부서 데이터 생성
    $departments = [
        [1, '총괄', null],
        [2, '개발부', 1],
        [3, '인사부', 1],
        [4, '프론트엔드팀', 2],
        [5, '백엔드팀', 2],
    ];

    $deptStmt = $pdo->prepare("
        INSERT INTO departments (id, name, parent_id, status, created_at, updated_at)
        VALUES (?, ?, ?, 'active', NOW(), NOW())
    ");

    foreach ($departments as $dept) {
        $deptStmt->execute($dept);
    }

    // 직원 데이터 생성
    $employees = [
        [1, 'EMP001', '홍길동', 'hong@example.com', 2, '부장'],
        [2, 'EMP002', '김철수', 'kim@example.com', 4, '대리'],
        [3, 'EMP003', '이영희', 'lee@example.com', 5, '사원'],
        [4, 'EMP004', '박민수', 'park@example.com', 3, '과장'],
    ];

    $empStmt = $pdo->prepare("
        INSERT INTO employees (id, employee_id, name, email, department_id, position, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, 'active', NOW(), NOW())
    ");

    foreach ($employees as $emp) {
        $empStmt->execute($emp);
    }

    echo "Test data created: " . count($departments) . " departments, " . count($employees) . " employees\n";
}
