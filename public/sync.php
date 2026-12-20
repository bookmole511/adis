<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
$config = require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/web_auth.php';

adis_require_web_api_auth($config);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['error' => 'POST required', 'status' => 'failed']);
    exit;
}

$rawBody = file_get_contents('php://input') ?: '';
$payload = [];
if ($rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['csrf_token'] ?? ($_POST['csrf_token'] ?? null));
if (!adis_csrf_is_valid(is_string($csrfToken) ? $csrfToken : null)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid CSRF token', 'status' => 'failed']);
    exit;
}

$mode = (string)($payload['mode'] ?? ($_POST['mode'] ?? 'normal'));
if (!in_array($mode, ['normal', 'consistency', 'mock'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Unsupported sync mode', 'status' => 'failed']);
    exit;
}

if ($mode === 'mock' && !(bool)$config->get('web.allow_mock', false)) {
    http_response_code(403);
    echo json_encode(['error' => 'Mock mode is disabled for the web API', 'status' => 'failed']);
    exit;
}

try {
    $database = new Adis\Core\Database($config);
    $logger = new Adis\Core\Logger($config);
    $memoryMonitor = new Adis\Utils\MemoryMonitor();
    $batchProcessor = new Adis\Utils\BatchProcessor(
        $config->get('sync.chunk_size'),
        $logger,
        $memoryMonitor
    );

    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);
    $syncLogRepository = new Adis\Repositories\SyncLogRepository($database);

    $ldapAdapter = match($mode) {
        'mock' => new Adis\Adapters\MockLdapAdapter($config, $logger, $database),
        default => new Adis\Adapters\LdapAdapter($config, $logger)
    };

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

    $results = $orchestrator->run($mode);

    echo json_encode($results);

} catch (\Exception $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
        'status' => 'failed'
    ]);
}
