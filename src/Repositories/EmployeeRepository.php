<?php

declare(strict_types=1);

namespace Adis\Repositories;

use Adis\Core\Database;
use Adis\Utils\GuidHelper;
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
                e.ad_object_guid,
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
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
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
                e.ad_object_guid,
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

        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function existsActiveGuid(string $guid): bool
    {
        $storedGuid = GuidHelper::toDatabaseHex($guid);
        if ($storedGuid === null) {
            return false;
        }

        $stmt = $this->database->getConnection()->prepare("
            SELECT 1
            FROM employees
            WHERE status = 'active' AND ad_object_guid = UNHEX(?)
            LIMIT 1
        ");
        $stmt->execute([$storedGuid]);
        return (bool)$stmt->fetchColumn();
    }

    public function findByEmployeeId(string $employeeId): ?array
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
                e.tmp_moved_at,
                e.created_at,
                e.updated_at
            FROM employees e
            WHERE e.employee_id = ?
            LIMIT 1
        ");

        $stmt->execute([$employeeId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? $this->hydrateRow($result) : null;
    }

    public function create(
        string $employeeId,
        string $name,
        ?string $email,
        ?string $position,
        int $departmentId
    ): int {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO employees (
                employee_id, name, email, position, department_id, is_active, status, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, 1, 'active', NOW(), NOW())
        ");
        $stmt->execute([$employeeId, $name, $email, $position, $departmentId]);

        return (int)$pdo->lastInsertId();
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
                e.ad_object_guid,
                e.status,
                e.tmp_moved_at,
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

        return $result ? $this->hydrateRow($result) : null;
    }

    /**
     * GUID로 직원 조회
     */
    public function findByGuid(string $guid): ?array
    {
        $storedGuid = GuidHelper::toDatabaseHex($guid);
        if ($storedGuid === null) {
            return null;
        }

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
                e.tmp_moved_at,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.ad_object_guid = UNHEX(?)
        ");

        $stmt->execute([$storedGuid]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? $this->hydrateRow($result) : null;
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
                e.ad_object_guid,
                e.status,
                e.tmp_moved_at,
                e.created_at,
                e.updated_at,
                d.name as department_name,
                d.ad_dn as department_ad_dn
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE e.status = 'deleted'
        ");

        $stmt->execute();
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * 직원 AD 정보 업데이트
     */
    public function updateAdInfo(int $id, string $adDn, string $adGuid): bool
    {
        $storedGuid = GuidHelper::toDatabaseHex($adGuid);
        if ($storedGuid === null) {
            return false;
        }

        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE employees
            SET ad_dn = ?, ad_object_guid = UNHEX(?), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$adDn, $storedGuid, $id]);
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

    public function markTmpMoved(int $id): bool
    {
        $stmt = $this->database->getConnection()->prepare("
            UPDATE employees
            SET tmp_moved_at = NOW(), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$id]);
    }

    public function syncHistoryTableAvailable(): bool
    {
        try {
            $this->database->getConnection()->query('SELECT 1 FROM employee_sync_histories LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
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
            GuidHelper::toDatabaseHex($data['ad_object_guid'] ?? null) ?? '',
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
                e.ad_object_guid,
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
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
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
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function hydrateRows(array $rows): array
    {
        return array_map(fn (array $row): array => $this->hydrateRow($row), $rows);
    }

    private function hydrateRow(array $row): array
    {
        $row['ad_object_guid'] = GuidHelper::fromDatabase($row['ad_object_guid'] ?? null);
        return $row;
    }
}
