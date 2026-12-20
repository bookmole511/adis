<?php

declare(strict_types=1);

namespace Adis\Tests\Unit;

use Adis\Services\SyncAlertService;
use Adis\Tests\Support\TestRuntime;
use PHPUnit\Framework\TestCase;

final class SyncAlertServiceTest extends TestCase
{
    private string $alertFile;
    private string $logFile;

    protected function setUp(): void
    {
        $this->alertFile = sys_get_temp_dir() . '/adis-phpunit-alert-' . bin2hex(random_bytes(4)) . '.json';
        $this->logFile = sys_get_temp_dir() . '/adis-phpunit-alert.log';
        if (is_file($this->alertFile)) {
            unlink($this->alertFile);
        }
    }

    protected function tearDown(): void
    {
        if (is_file($this->alertFile)) {
            unlink($this->alertFile);
        }
    }

    public function testEmptyWebhookLogsLocallyAndWritesDashboardAlert(): void
    {
        $config = TestRuntime::config([
            'logging' => ['level' => 'INFO', 'file' => $this->logFile],
            'alerts' => [
                'webhook_url' => '',
                'mail_to' => '',
                'file' => $this->alertFile,
            ],
        ]);
        $logger = TestRuntime::logger($config);
        $service = new SyncAlertService($config, $logger);

        $service->notify('failed', [
            'mode' => 'mock',
            'message' => 'LDAP bind failed',
            'error_count' => 1,
        ]);

        $alert = $service->currentAlert();
        $this->assertIsArray($alert);
        $this->assertSame('failed', $alert['status']);
        $this->assertSame('LDAP bind failed', $alert['message']);

        $log = (string)file_get_contents($this->logFile);
        $this->assertStringContainsString('Sync alert', $log);
        $this->assertStringContainsString('ALERT_WEBHOOK_URL is empty', $log);
        $this->assertStringNotContainsString('http://', $log);
    }

    public function testPartialSummaryAndClearOnSuccess(): void
    {
        $summary = SyncAlertService::summarizeResults([
            'departments' => ['failed' => 1, 'errors' => [['error' => 'rename failed']]],
            'users' => ['failed' => 0, 'errors' => []],
        ]);
        $this->assertTrue($summary['partial']);
        $this->assertGreaterThan(0, $summary['error_count']);

        $config = TestRuntime::config([
            'alerts' => ['file' => $this->alertFile, 'webhook_url' => '', 'mail_to' => ''],
        ]);
        $service = new SyncAlertService($config, TestRuntime::logger($config));
        $service->notify('partial', ['mode' => 'normal', 'message' => $summary['message'], 'error_count' => 1]);
        $this->assertSame('partial', $service->currentAlert()['status'] ?? null);

        $service->clear();
        $this->assertNull($service->currentAlert());
    }
}
