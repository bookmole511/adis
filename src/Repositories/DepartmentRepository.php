<?php

declare(strict_types=1);

namespace Adis\Repositories;

use Adis\Core\Database;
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
            SELECT id, name, parent_id, ad_dn, LOWER(HEX(ad_object_guid)) AS ad_object_guid, status, created_at, updated_at
            FROM departments
            WHERE status = 'active'
            ORDER BY parent_id ASC, name ASC
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 특정 부서 조회
     */
    public function findById(int $id): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, LOWER(HEX(ad_object_guid)) AS ad_object_guid, status, created_at, updated_at
            FROM departments
            WHERE id = ?
        ");

        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * GUID로 부서 조회
     */
    public function findByGuid(string $guid): ?array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, LOWER(HEX(ad_object_guid)) AS ad_object_guid, status, created_at, updated_at
            FROM departments
            WHERE ad_object_guid = UNHEX(?)
        ");

        $stmt->execute([$guid]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return $result ?: null;
    }

    /**
     * 삭제된 부서 조회
     */
    public function fetchDeletedDepartments(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, LOWER(HEX(ad_object_guid)) AS ad_object_guid, status, created_at, updated_at
            FROM departments
            WHERE status = 'deleted'
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 부서 AD 정보 업데이트
     */
    public function updateAdInfo(int $id, string $adDn, string $adGuid): bool
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            UPDATE departments
            SET ad_dn = ?, ad_object_guid = UNHEX(?), updated_at = NOW()
            WHERE id = ?
        ");

        return $stmt->execute([$adDn, $adGuid, $id]);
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

    /**
     * 모든 부서 조회 (정합성 모드용)
     */
    public function fetchAllDepartments(): array
    {
        $pdo = $this->database->getConnection();

        $stmt = $pdo->prepare("
            SELECT id, name, parent_id, ad_dn, LOWER(HEX(ad_object_guid)) AS ad_object_guid, status, created_at, updated_at
            FROM departments
            ORDER BY id ASC
        ");

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}