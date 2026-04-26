<?php

declare(strict_types=1);

$config = require_once __DIR__ . '/../config/config.php';

// CLI 옵션 파싱
$options = getopt('', ['mock', 'consistency', 'help']);

if (isset($options['help'])) {
    echo "ADIS - Active Directory Information Synchronization System\n\n";
    echo "Usage: php sync.php [options]\n\n";
    echo "Options:\n";
    echo "  --mock         Use mock LDAP adapter for testing\n";
    echo "  --consistency  Run in consistency mode (compares AD and DB)\n";
    echo "  --help         Show this help message\n\n";
    echo "Examples:\n";
    echo "  php sync.php                           # Normal sync\n";
    echo "  php sync.php --mock                    # Test sync with mock adapter\n";
    echo "  php sync.php --consistency            # Consistency check sync\n";
    exit(0);
}

try {
    // 의존성 주입
    $database = new Adis\Core\Database($config);
    $logger = new Adis\Core\Logger($config, isset($options['mock']));
    $memoryMonitor = new Adis\Utils\MemoryMonitor();

    // LDAP 어댑터 선택
    if (isset($options['mock'])) {
        echo "MOCK MODE enabled: LDAP operations are simulated and visible in stdout.\n";
        $ldapAdapter = new Adis\Adapters\MockLdapAdapter($config, $logger, $database);
        $logger->info('Using Mock LDAP Adapter');
    } else {
        $ldapAdapter = new Adis\Adapters\LdapAdapter($config, $logger);
        $logger->info('Using Real LDAP Adapter');
    }

    // 연결 및 바인딩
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

    // 동기화 모드 결정
    if (isset($options['consistency'])) {
        $mode = 'consistency';
    } elseif (isset($options['mock'])) {
        $mode = 'mock';
    } else {
        $mode = 'normal';
    }

    // 오케스트레이터 실행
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

    // 결과 출력
    echo "\n=== ADIS Sync Results ===\n";
    echo "Mode: " . strtoupper($mode) . "\n";
    echo "Duration: {$results['performance']['duration_seconds']} seconds\n";
    echo "Peak Memory: {$results['performance']['peak_memory_mb']} MB\n\n";

    echo "Departments:\n";
    echo "  Total: " . ($results['departments']['total'] ?? 0) . "\n";
    echo "  Created: " . (isset($results['departments']['created']) ? $results['departments']['created'] : 0) . "\n";
    echo "  Updated: " . (isset($results['departments']['updated']) ? $results['departments']['updated'] : 0) . "\n";
    echo "  Unchanged: " . (isset($results['departments']['unchanged']) ? $results['departments']['unchanged'] : 0) . "\n";
    echo "  Moved to tmp: " . (isset($results['departments']['moved_to_tmp']) ? $results['departments']['moved_to_tmp'] : 0) . "\n";
    echo "  Deleted: " . (isset($results['departments']['deleted']) ? $results['departments']['deleted'] : 0) . "\n\n";

    echo "Users:\n";
    echo "  Total: " . ($results['users']['total'] ?? 0) . "\n";
    echo "  Created: " . (isset($results['users']['created']) ? $results['users']['created'] : 0) . "\n";
    echo "  Updated: " . (isset($results['users']['updated']) ? $results['users']['updated'] : 0) . "\n";
    echo "  Unchanged: " . (isset($results['users']['unchanged']) ? $results['users']['unchanged'] : 0) . "\n";
    echo "  Moved to tmp: " . (isset($results['users']['moved_to_tmp']) ? $results['users']['moved_to_tmp'] : 0) . "\n";
    echo "  Deleted: " . (isset($results['users']['deleted']) ? $results['users']['deleted'] : 0) . "\n\n";

    if (isset($options['mock'])) {
        echo "User Details:\n";
        echo "  Created users: " . formatList($results['users']['created_users'] ?? []) . "\n";
        echo "  Updated users: " . formatList($results['users']['updated_users'] ?? []) . "\n";
        echo "  Unchanged users: " . formatList($results['users']['unchanged_users'] ?? []) . "\n\n";
    }

    if (isset($results['cleanup'])) {
        echo "Cleanup:\n";
        echo "  Tmp departments deleted: {$results['cleanup']['tmp_departments_deleted']}\n";
        echo "  Tmp users deleted: {$results['cleanup']['tmp_users_deleted']}\n\n";
    }

    if (isset($results['ad_data'])) {
        echo "AD Data:\n";
        echo "  Departments: {$results['ad_data']['departments']}\n";
        echo "  Users: {$results['ad_data']['users']}\n\n";
    }

    $exitCode = 0;

} catch (Exception $e) {
    echo "\nERROR: " . $e->getMessage() . "\n";
    $logger->error('Sync failed', ['error' => $e->getMessage()]);
    $exitCode = 1;
} finally {
    // 연결 해제
    if (isset($ldapAdapter)) {
        $ldapAdapter->disconnect();
    }
}

exit($exitCode);

function formatList(array $items, int $limit = 20): string
{
    if ($items === []) {
        return '-';
    }

    $visibleItems = array_slice($items, 0, $limit);
    $formatted = implode(', ', $visibleItems);
    $remaining = count($items) - count($visibleItems);

    if ($remaining > 0) {
        $formatted .= " ... +{$remaining} more";
    }

    return $formatted;
}
