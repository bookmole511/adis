<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Core\Config;
use Adis\Core\Logger;

final class SyncAlertService
{
    public function __construct(
        private Config $config,
        private Logger $logger
    ) {}

    /**
     * Clear the dashboard alert after a fully successful sync.
     */
    public function clear(): void
    {
        $path = $this->alertFile();
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Record a failure or partial failure. Empty webhook/mail settings stay local.
     *
     * @param array<string, mixed> $context
     */
    public function notify(string $status, array $context = []): void
    {
        if (!in_array($status, ['failed', 'partial'], true)) {
            return;
        }

        $payload = [
            'status' => $status,
            'mode' => $context['mode'] ?? null,
            'message' => (string)($context['message'] ?? ('Sync ' . $status)),
            'error_count' => (int)($context['error_count'] ?? 0),
            'created_at' => date('c'),
        ];

        $this->writeAlert($payload);
        $this->logger->error('Sync alert', [
            'status' => $payload['status'],
            'mode' => $payload['mode'],
            'message' => $payload['message'],
            'error_count' => $payload['error_count'],
        ]);

        $webhookUrl = trim((string)$this->config->get('alerts.webhook_url', ''));
        if ($webhookUrl === '') {
            $this->logger->info('Sync alert webhook skipped because ALERT_WEBHOOK_URL is empty');
        } else {
            $this->postWebhook($webhookUrl, $payload);
        }

        $mailTo = trim((string)$this->config->get('alerts.mail_to', ''));
        if ($mailTo === '') {
            $this->logger->info('Sync alert mail skipped because ALERT_MAIL_TO is empty');
        } else {
            $this->sendMail($mailTo, $payload);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function currentAlert(): ?array
    {
        return self::readAlertFile($this->alertFile());
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readAlertFile(string $path): ?array
    {
        if ($path === '' || !is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !in_array(($decoded['status'] ?? ''), ['failed', 'partial'], true)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Summarize per-item failures that did not abort the whole run.
     *
     * @param array<string, mixed> $results
     * @return array{partial: bool, error_count: int, message: string}
     */
    public static function summarizeResults(array $results): array
    {
        $errorCount = 0;
        $failed = (int)($results['departments']['failed'] ?? 0) + (int)($results['users']['failed'] ?? 0);

        foreach (['departments', 'users', 'cleanup'] as $section) {
            $errors = $results[$section]['errors'] ?? [];
            if (is_array($errors)) {
                $errorCount += count($errors);
            }
        }

        $errorCount = max($errorCount, $failed);
        $partial = $errorCount > 0 || $failed > 0;

        return [
            'partial' => $partial,
            'error_count' => $errorCount,
            'message' => $partial
                ? "Sync completed with {$errorCount} item error(s)"
                : 'Sync completed successfully',
        ];
    }

    private function alertFile(): string
    {
        $path = (string)$this->config->get('alerts.file', '');
        if ($path === '') {
            return dirname(__DIR__, 2) . '/storage/logs/last-sync-alert.json';
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeAlert(array $payload): void
    {
        $path = $this->alertFile();
        $dir = dirname($path);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $path,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n",
            LOCK_EX
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postWebhook(string $url, array $payload): void
    {
        if (!preg_match('#^https?://#i', $url)) {
            $this->logger->error('Sync alert webhook URL is not HTTP(S); notification was not sent');
            return;
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $body === false ? '{}' : $body,
                'timeout' => 3,
                'ignore_errors' => true,
            ],
        ]);

        $result = @file_get_contents($url, false, $context);
        if ($result === false) {
            $this->logger->error('Sync alert webhook request failed');
            return;
        }

        $this->logger->info('Sync alert webhook request completed');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendMail(string $to, array $payload): void
    {
        $from = trim((string)$this->config->get('alerts.mail_from', 'adis@localhost'));
        $subject = 'ADIS sync ' . ($payload['status'] ?? 'alert');
        $body = ($payload['message'] ?? 'Sync alert') . "\nMode: " . ($payload['mode'] ?? '') . "\n";
        $headers = 'From: ' . ($from !== '' ? $from : 'adis@localhost');

        $sent = @mail($to, $subject, $body, $headers);
        if (!$sent) {
            $this->logger->error('Sync alert mail could not be sent');
            return;
        }

        $this->logger->info('Sync alert mail sent');
    }
}
