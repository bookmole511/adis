<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$config = require_once __DIR__ . '/../config/config.php';

header('Content-Type: application/json');

try {
    $mode = $_GET['mode'] ?? 'normal';

    // 의존성 주입
    $database = new Adis\Core\Database($config);
    $logger = new Adis\Core\Logger($config);
    $memoryMonitor = new Adis\Utils\MemoryMonitor();
    $batchProcessor = new Adis\Utils\BatchProcessor($logger, $memoryMonitor);

    // Repository들
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);
    $syncLogRepository = new Adis\Repositories\SyncLogRepository($database);

    // LDAP 어댑터 선택
    $ldapAdapter = match($mode) {
        'mock' => new Adis\Adapters\MockLdapAdapter($config, $logger, $database),
        default => new Adis\Adapters\LdapAdapter($config, $logger)
    };

    // SyncOrchestrator 생성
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

    // 동기화 실행
    $results = $orchestrator->run($mode);

    echo json_encode($results);

} catch (\Exception $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
        'status' => 'error'
    ]);
}