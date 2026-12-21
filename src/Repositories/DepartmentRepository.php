<?php

declare(strict_types=1);

namespace Adis\Repositories;

use Adis\Core\Database;
use Adis\Utils\GuidHelper;
use PDO;

final class DepartmentRepository
{
    public function __construct(
        private Database $database
    ) {}

    /**
     * 활성 부서 조회 (트리 구조용)
     */
    public function fetchActiveDepartments(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, created_at, updated_at
            FROM departments
            WHERE status = 'active'
            ORDER BY parent_id ASC, name ASC
        ");

        $stmt->execute();
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * 특정 부서 조회
     */
    public function findById(int $id): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, tmp_moved_at, created_at, updated_at
            FROM departments
            WHERE id = ?
        ");

        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? $this->hydrateRow($result) : null;
    }

    /**
     * GUID로 부서 조회
     */
    public function findByGuid(string $guid): ?array
    {
        $storedGuid = GuidHelper::toDatabaseHex($guid);
        if ($storedGuid === null) {
            return null;
        }

        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, tmp_moved_at, created_at, updated_at
            FROM departments
            WHERE ad_object_guid = UNHEX(?)
        ");

        $stmt->execute([$storedGuid]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? $this->hydrateRow($result) : null;
    }

    /**
     * 삭제된 부서 조회
     */
    public function fetchDeletedDepartments(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, tmp_moved_at, created_at, updated_at
            FROM departments
            WHERE status = 'deleted'
        ");

        $stmt->execute();
        return $this->hydrateRows($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * 부서 AD 정보 업데이트
     */
    public function updateAdInfo(int $id, string $adDn, string $adGuid): bool
    {
        $storedGuid = GuidHelper::toDatabaseHex($adGuid);
        if ($storedGuid === null) {
            return false;
        }

        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE departments
            SET ad_dn = ?, ad_object_guid = UNHEX(?), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$adDn, $storedGuid, $id]);
    }

    /**
     * 부서 상태 업데이트
     */
    public function updateStatus(int $id, string $status): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE departments
            SET status = ?, updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$status, $id]);
    }

    public function markTmpMoved(int $id): bool
    {
        $stmt = $this->database->getConnection()->prepare("
            UPDATE departments
            SET tmp_moved_at = NOW(), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$id]);
    }

    public function findByName(string $name): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, tmp_moved_at, created_at, updated_at
            FROM departments
            WHERE name = ?
            LIMIT 1
        ");

        $stmt->execute([$name]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ? $this->hydrateRow($result) : null;
    }

    public function create(string $name, ?int $parentId): int
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            INSERT INTO departments (name, parent_id, status, created_at, updated_at)
            VALUES (?, ?, 'active', NOW(), NOW())
        ");
        $stmt->execute([$name, $parentId]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * 모든 부서 조회 (정합성 모드용)
     */
    public function fetchAllDepartments(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, ad_object_guid, status, created_at, updated_at
            FROM departments
            ORDER BY id ASC
        ");

        $stmt->execute();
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
