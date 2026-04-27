<?php

declare(strict_types=1);

namespace Adis\Repositories;

use Adis\Core\Database;
use PDO;

final class EmployeeRepository
{
    public function __construct(
        private Database $database
    ) {}

    /**
     * 활성 직원 조회
     */
    public function fetchActiveEmployees(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.status = 'active'
            ORDER BY e.department_id ASC, e.name ASC
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countActiveEmployees(): int
    {
        $stmt = $this->database->getConnection()->prepare("
            SELECT COUNT(*) FROM employees WHERE status = 'active'
        ");
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function countAllEmployees(): int
    {
        $stmt = $this->database->getConnection()->prepare("
            SELECT COUNT(*) FROM employees
        ");
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function fetchActiveEmployeesPage(int $limit, int $offset): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.status = 'active'
            ORDER BY e.department_id ASC, e.name ASC, e.id ASC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function existsActiveGuid(string $guid): bool
    {
        $stmt = $this->database->getConnection()->prepare("
            SELECT 1
            FROM employees
            WHERE status = 'active' AND ad_object_guid = UNHEX(?)
            LIMIT 1
        ");
        $stmt->execute([$guid]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * 특정 직원 조회
     */
    public function findById(int $id): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.id = ?
        ");

        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * GUID로 직원 조회
     */
    public function findByGuid(string $guid): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.ad_object_guid = UNHEX(?)
        ");

        $stmt->execute([$guid]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * 삭제된 직원 조회
     */
    public function fetchDeletedEmployees(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.status = 'deleted'
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 직원 AD 정보 업데이트
     */
    public function updateAdInfo(int $id, string $adDn, string $adGuid): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE employees
            SET ad_dn = ?, ad_object_guid = UNHEX(?), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$adDn, $adGuid, $id]);
    }

    /**
     * 직원 상태 업데이트
     */
    public function updateStatus(int $id, string $status): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE employees
            SET status = ?, updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$status, $id]);
    }

    public function recordSyncHistory(array $data): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO employee_sync_histories (
                sync_date,
                employee_id,
                employee_no,
                action,
                ad_object_guid,
                old_dn,
                new_dn,
                details,
                created_at
            ) VALUES (
                CURDATE(), ?, ?, ?, UNHEX(NULLIF(?, '')), ?, ?, ?, NOW()
            )
        ");

        return $stmt->execute([
            $data['employee_id'] ?? null,
            $data['employee_no'] ?? null,
            $data['action'] ?? '',
            $data['ad_object_guid'] ?? '',
            $data['old_dn'] ?? null,
            $data['new_dn'] ?? null,
            json_encode($data['details'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * 모든 직원 조회 (정합성 모드용)
     */
    public function fetchAllEmployees(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                LOWER(HEX(e.ad_object_guid)) AS ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            ORDER BY e.id ASC
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 부서별 직원 조회
     */
    public function fetchEmployeesByDepartment(int $departmentId): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT
                e.id,
                e.employee_id,
                e.name,
                e.email,
                e.department_id,
                e.position,
                e.ad_dn,
                e.ad_object_guid,
                e.status,
                e.created_at,
                e.updated_at
            FROM employees e
            WHERE e.department_id = ? AND e.status = 'active'
            ORDER BY e.name ASC
        ");

        $stmt->execute([$departmentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
