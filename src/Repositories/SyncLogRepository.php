<?php

declare(strict_types=1);

namespace Adis\Repositories;

use Adis\Core\Database;
use PDO;

final class SyncLogRepository
{
    public function __construct(
        private Database $database
    ) {}

    /**
     * 동기화 로그 기록
     */
    public function record(array $data): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO sync_logs (
                sync_type,
                mode,
                total_departments,
                total_employees,
                created_departments,
                updated_departments,
                deleted_departments,
                created_employees,
                updated_employees,
                deleted_employees,
                moved_to_tmp_departments,
                moved_to_tmp_employees,
                tmp_cleanup_departments,
                tmp_cleanup_employees,
                start_time,
                end_time,
                duration_seconds,
                memory_peak_mb,
                status,
                error_message,
                created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()
            )
        ");

        $params = [
            $data['sync_type'] ?? 'full',
            $data['mode'] ?? 'normal',
            $data['total_departments'] ?? 0,
            $data['total_employees'] ?? 0,
            $data['created_departments'] ?? 0,
            $data['updated_departments'] ?? 0,
            $data['deleted_departments'] ?? 0,
            $data['created_employees'] ?? 0,
            $data['updated_employees'] ?? 0,
            $data['deleted_employees'] ?? 0,
            $data['moved_to_tmp_departments'] ?? 0,
            $data['moved_to_tmp_employees'] ?? 0,
            $data['tmp_cleanup_departments'] ?? 0,
            $data['tmp_cleanup_employees'] ?? 0,
            $data['start_time'] ?? null,
            $data['end_time'] ?? null,
            $data['duration_seconds'] ?? 0,
            $data['memory_peak_mb'] ?? 0,
            $data['status'] ?? 'success',
            $data['error_message'] ?? null,
        ];

        return $stmt->execute($params);
    }

    /**
     * 최근 동기화 로그 조회
     */
    public function getRecentLogs(int $limit = 10): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                id,
                sync_type,
                mode,
                total_departments,
                total_employees,
                created_departments,
                updated_departments,
                deleted_departments,
                created_employees,
                updated_employees,
                deleted_employees,
                moved_to_tmp_departments,
                moved_to_tmp_employees,
                tmp_cleanup_departments,
                tmp_cleanup_employees,
                start_time,
                end_time,
                duration_seconds,
                memory_peak_mb,
                status,
                error_message,
                created_at
            FROM sync_logs
            ORDER BY created_at DESC
            LIMIT ?
        ");

        $stmt->execute([$limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 마지막 성공 동기화 조회
     */
    public function getLastSuccessfulSync(): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                id,
                sync_type,
                mode,
                total_departments,
                total_employees,
                created_departments,
                updated_departments,
                deleted_departments,
                created_employees,
                updated_employees,
                deleted_employees,
                moved_to_tmp_departments,
                moved_to_tmp_employees,
                tmp_cleanup_departments,
                tmp_cleanup_employees,
                start_time,
                end_time,
                duration_seconds,
                memory_peak_mb,
                status,
                error_message,
                created_at
            FROM sync_logs
            WHERE status = 'success'
            ORDER BY created_at DESC
            LIMIT 1
        ");

        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * 동기화 통계 조회
     */
    public function getSyncStatistics(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) as total_syncs,
                SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as successful_syncs,
                SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) as failed_syncs,
                AVG(duration_seconds) as avg_duration,
                MAX(memory_peak_mb) as max_memory_usage,
                MAX(created_at) as last_sync_time
            FROM sync_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ");

        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}