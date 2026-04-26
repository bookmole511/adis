<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Core\Logger;

final class DeltaDetector
{
    private const HASH_EXCLUDED_FIELDS = [
        'ad_dn',
        'ad_object_guid',
        'last_sync_at',
        'updated_at',
        'created_at',
    ];

    public function __construct(
        private Logger $logger
    ) {}

    /**
     * Detect department records that need to be created or updated in AD.
     */
    public function detectDepartmentChanges(array $dbDepartments, array $adDepartments): array
    {
        $changes = ['create' => [], 'update' => []];
        $adByGuid = $this->indexByGuid($adDepartments, 'objectGUID');

        foreach ($dbDepartments as $dbDept) {
            $guid = $dbDept['ad_object_guid'] ?? null;
            $adDept = $guid ? ($adByGuid[$guid] ?? null) : null;

            if ($adDept === null) {
                $changes['create'][] = $dbDept;
                continue;
            }

            if ($this->needsUpdate($dbDept, $adDept)) {
                $changes['update'][] = $dbDept;
            }
        }

        $this->logger->info('Department changes detected', [
            'create_count' => count($changes['create']),
            'update_count' => count($changes['update']),
        ]);

        return $changes;
    }

    /**
     * Detect user records that need to be created or updated in AD.
     */
    public function detectUserChanges(array $dbUsers, array $adUsers): array
    {
        $changes = ['create' => [], 'update' => []];
        $adByGuid = $this->indexByGuid($adUsers, 'objectGUID');

        foreach ($dbUsers as $dbUser) {
            $guid = $dbUser['ad_object_guid'] ?? null;
            $adUser = $guid ? ($adByGuid[$guid] ?? null) : null;

            if ($adUser === null) {
                $changes['create'][] = $dbUser;
                continue;
            }

            if ($this->needsUpdate($dbUser, $adUser)) {
                $changes['update'][] = $dbUser;
            }
        }

        $this->logger->info('User changes detected', [
            'create_count' => count($changes['create']),
            'update_count' => count($changes['update']),
        ]);

        return $changes;
    }

    /**
     * Detect AD departments that no longer exist in DB active rows.
     */
    public function detectDeletedDepartments(array $dbDepartments, array $adDepartments): array
    {
        $deleted = $this->findMissingFromDb($dbDepartments, $adDepartments);

        $this->logger->info('Deleted departments detected', [
            'count' => count($deleted),
        ]);

        return $deleted;
    }

    /**
     * Detect AD users that no longer exist in DB active rows.
     */
    public function detectDeletedUsers(array $dbUsers, array $adUsers): array
    {
        $deleted = $this->findMissingFromDb($dbUsers, $adUsers);

        $this->logger->info('Deleted users detected', [
            'count' => count($deleted),
        ]);

        return $deleted;
    }

    /**
     * Check whether an AD entry differs from the DB row identity fields.
     */
    public function needsUpdate(array $dbRow, array $adEntry): bool
    {
        if (($dbRow['ad_dn'] ?? null) !== ($adEntry['dn'] ?? null)) {
            return true;
        }

        if (($dbRow['ad_object_guid'] ?? null) !== ($adEntry['objectGUID'] ?? null)) {
            return true;
        }

        return false;
    }

    /**
     * Compute a stable hash for DB business data.
     */
    public function computeDataHash(array $row): string
    {
        foreach (self::HASH_EXCLUDED_FIELDS as $field) {
            unset($row[$field]);
        }

        ksort($row);

        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    private function findMissingFromDb(array $dbRows, array $adEntries): array
    {
        $dbByGuid = $this->indexByGuid($dbRows, 'ad_object_guid');
        $deleted = [];

        foreach ($adEntries as $adEntry) {
            $guid = $adEntry['objectGUID'] ?? null;
            if ($guid !== null && !isset($dbByGuid[$guid])) {
                $deleted[] = $adEntry;
            }
        }

        return $deleted;
    }

    private function indexByGuid(array $rows, string $guidKey): array
    {
        $indexed = [];

        foreach ($rows as $row) {
            $guid = $row[$guidKey] ?? null;
            if ($guid !== null && $guid !== '') {
                $indexed[$guid] = $row;
            }
        }

        return $indexed;
    }
}
