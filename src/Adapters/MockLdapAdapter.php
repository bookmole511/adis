<?php

declare(strict_types=1);

namespace Adis\Adapters;

use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Core\Database;
use Adis\Utils\GuidHelper;

final class MockLdapAdapter implements LdapAdapterInterface
{
    private Config $config;
    private Logger $logger;
    private ?Database $database;
    private array $entries = [];
    private bool $connected = false;

    public function __construct(Config $config, Logger $logger, ?Database $database = null)
    {
        $this->config = $config;
        $this->logger = $logger;
        $this->database = $database;
    }

    public function connectAndBind(): void
    {
        if ($this->connected) {
            return;
        }

        $this->connected = true;
        $this->logger->info('Mock LDAP connection established', [
            'base_dn' => (string)$this->config->get('ldap.base_dn', ''),
        ]);

        if ($this->database !== null && empty($this->entries)) {
            $this->seedEntriesFromDatabase();
        }
    }

    public function disconnect(): void
    {
        $this->connected = false;
        $this->logger->info('Mock LDAP connection closed');
    }

    public function fetchGuidByDn(string $dn): ?string
    {
        $this->ensureConnected();

        foreach ($this->entries as $entry) {
            if (($entry['dn'] ?? null) === $dn) {
                return $entry['objectGUID'] ?? null;
            }
        }

        return null;
    }

    public function fetchDnByGuid(string $guid): ?string
    {
        $this->ensureConnected();

        foreach ($this->entries as $entry) {
            $entryGuid = GuidHelper::normalizeGuid((string)($entry['objectGUID'] ?? ''));
            $wantedGuid = GuidHelper::normalizeGuid($guid);
            if ($entryGuid !== null && $wantedGuid !== null && $entryGuid === $wantedGuid) {
                return $entry['dn'] ?? null;
            }
        }

        return null;
    }

    public function fetchUserDnBySamAccountName(string $samAccountName): ?string
    {
        $this->ensureConnected();

        $samAccountName = trim($samAccountName);
        if ($samAccountName === '') {
            return null;
        }

        foreach ($this->entries as $entry) {
            if (!isset($entry['objectClass']) || !in_array('user', $entry['objectClass'], true)) {
                continue;
            }
            if (in_array('computer', $entry['objectClass'], true)) {
                continue;
            }

            $entrySam = (string)($entry['samAccountName'] ?? $entry['samaccountname'] ?? '');
            if ($entrySam !== '' && strcasecmp($entrySam, $samAccountName) === 0) {
                return $entry['dn'] ?? null;
            }
        }

        return null;
    }

    public function fetchEntry(string $dn, array $attributes = []): ?array
    {
        $this->ensureConnected();

        foreach ($this->entries as $entry) {
            if (($entry['dn'] ?? null) === $dn) {
                if ($attributes === []) {
                    $copy = $entry;
                    unset($copy['unicodePwd']);
                    return $copy;
                }

                return $this->filterAttributes($entry, $attributes);
            }
        }

        return null;
    }

    public function searchOuBasic(string $baseDn, array $attributes = []): array
    {
        $this->ensureConnected();

        $ous = [];
        foreach ($this->entries as $entry) {
            if (isset($entry['objectClass']) &&
                in_array('organizationalUnit', $entry['objectClass']) &&
                $this->isUnderBaseDn($entry['dn'], $baseDn)) {
                $ous[] = $this->filterAttributes($entry, array_merge(['ou', 'objectGUID'], $attributes));
            }
        }

        return $ous;
    }

    public function searchUsersBasic(string $baseDn, array $attributes = []): array
    {
        $this->ensureConnected();

        $users = [];
        foreach ($this->entries as $entry) {
            if (isset($entry['objectClass']) &&
                in_array('user', $entry['objectClass']) &&
                !in_array('computer', $entry['objectClass']) &&
                $this->isUnderBaseDn($entry['dn'], $baseDn)) {
                $users[] = $this->filterAttributes($entry, array_merge(['cn', 'samAccountName', 'objectGUID'], $attributes));
            }
        }

        return $users;
    }

    public function searchOuFull(string $baseDn, array $attributes = []): array
    {
        return $this->searchOuBasic($baseDn, array_merge(['whenCreated', 'whenChanged', 'description'], $attributes));
    }

    public function searchOuFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array
    {
        return $this->slicePage($this->searchOuFull($baseDn, $attributes), $pageSize, $cookie);
    }

    public function searchUsersFull(string $baseDn, array $attributes = []): array
    {
        return $this->searchUsersBasic($baseDn, array_merge(['whenCreated', 'whenChanged', 'department', 'title', 'mail', 'displayName', 'userPrincipalName'], $attributes));
    }

    public function searchUsersFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array
    {
        return $this->slicePage($this->searchUsersFull($baseDn, $attributes), $pageSize, $cookie);
    }

    public function createOu(string $dn, array $attributes = []): bool
    {
        $this->ensureConnected();

        if ($this->dnExists($dn)) {
            $this->logger->error('Mock OU creation failed', ['dn' => $dn, 'error' => 'Entry already exists']);
            return false;
        }

        $guid = $this->generateGuid();

        $entry = array_merge([
            'dn' => $dn,
            'objectClass' => ['top', 'organizationalUnit'],
            'objectGUID' => $guid,
            'ou' => $this->extractOuFromDn($dn),
            'whenCreated' => date('YmdHis.0Z'),
            'whenChanged' => date('YmdHis.0Z'),
        ], $attributes);

        $this->entries[] = $entry;
        $this->logger->info('Mock OU created', ['dn' => $dn, 'guid' => $guid]);

        return true;
    }

    public function createUser(string $dn, array $attributes = []): bool
    {
        $this->ensureConnected();

        if ($this->dnExists($dn)) {
            $this->logger->error('Mock user creation failed', ['dn' => $dn, 'error' => 'Entry already exists']);
            return false;
        }

        $guid = $this->generateGuid();
        unset($attributes['unicodePwd']);

        $entry = array_merge([
            'dn' => $dn,
            'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
            'objectGUID' => $guid,
            'cn' => $this->extractCnFromDn($dn),
            'samAccountName' => $attributes['samAccountName'] ?? $this->extractCnFromDn($dn),
            'userAccountControl' => '514',
            'whenCreated' => date('YmdHis.0Z'),
            'whenChanged' => date('YmdHis.0Z'),
        ], $attributes);

        $entry['userAccountControl'] = '512';
        $entry['pwdLastSet'] = '0';

        $this->entries[] = $entry;
        $this->logger->info('Mock user created', ['dn' => $dn, 'guid' => $guid]);

        return true;
    }

    public function updateEntry(string $dn, array $attributes): bool
    {
        $this->ensureConnected();

        foreach ($this->entries as &$entry) {
            if (($entry['dn'] ?? null) === $dn) {
                $entry = array_merge($entry, $attributes);
                $entry['whenChanged'] = date('YmdHis.0Z');
                $this->logger->info('Mock entry updated', ['dn' => $dn]);
                return true;
            }
        }

        return false;
    }

    public function deleteEntry(string $dn): bool
    {
        $this->ensureConnected();

        foreach ($this->entries as $key => $entry) {
            if (($entry['dn'] ?? null) === $dn) {
                unset($this->entries[$key]);
                $this->entries = array_values($this->entries); // Reindex
                $this->logger->info('Mock entry deleted', ['dn' => $dn]);
                return true;
            }
        }

        return false;
    }

    public function moveEntry(string $dn, string $newParentDn, string $newRdn): bool
    {
        $this->ensureConnected();

        $newDn = $newRdn . ',' . $newParentDn;
        if (!$this->rewriteSubtreeDns($dn, $newDn)) {
            return false;
        }

        $this->logger->info('Mock entry moved', ['oldDn' => $dn, 'newDn' => $newDn]);
        return true;
    }

    public function renameEntry(string $dn, string $newRdn): bool
    {
        $this->ensureConnected();

        $parts = explode(',', $dn, 2);
        if (!isset($parts[1])) {
            return false;
        }

        $newDn = $newRdn . ',' . $parts[1];
        if (!$this->rewriteSubtreeDns($dn, $newDn)) {
            return false;
        }

        $this->logger->info('Mock entry renamed', ['oldDn' => $dn, 'newDn' => $newDn]);
        return true;
    }

    /**
     * Keep mock DN updates consistent with LDAP: renaming or moving an OU
     * also rewrites nested department and user DNs.
     */
    private function rewriteSubtreeDns(string $oldDn, string $newDn): bool
    {
        $found = false;

        foreach ($this->entries as &$entry) {
            $entryDn = (string)($entry['dn'] ?? '');
            if ($entryDn === '') {
                continue;
            }

            if (strcasecmp($entryDn, $oldDn) === 0) {
                $entry['dn'] = $newDn;
                $entry['whenChanged'] = date('YmdHis.0Z');
                $found = true;
                continue;
            }

            if ($this->isDescendantDn($entryDn, $oldDn)) {
                $entry['dn'] = substr($entryDn, 0, -strlen($oldDn)) . $newDn;
                $entry['whenChanged'] = date('YmdHis.0Z');
            }
        }
        unset($entry);

        return $found;
    }

    private function isDescendantDn(string $dn, string $baseDn): bool
    {
        $tail = ',' . $baseDn;
        return strlen($dn) > strlen($tail)
            && strcasecmp(substr($dn, -strlen($tail)), $tail) === 0;
    }

    private function ensureConnected(): void
    {
        if (!$this->connected) {
            $this->connectAndBind();
        }
    }

    private function isUnderBaseDn(string $dn, string $baseDn): bool
    {
        return str_ends_with($dn, $baseDn) || $dn === $baseDn;
    }

    private function filterAttributes(array $entry, array $attributes): array
    {
        $filtered = [];
        foreach ($attributes as $attr) {
            if (isset($entry[$attr])) {
                $filtered[$attr] = $entry[$attr];
            }
        }
        $filtered['dn'] = $entry['dn'];
        return $filtered;
    }

    private function generateGuid(): string
    {
        // Return a 32-character UUID hex string matching GuidHelper application format.
        return GuidHelper::generateRandomGuid();
    }

    private function dnExists(string $dn): bool
    {
        foreach ($this->entries as $entry) {
            if (strcasecmp((string)($entry['dn'] ?? ''), $dn) === 0) {
                return true;
            }
        }

        return false;
    }

    private function slicePage(array $entries, int $pageSize, ?string $cookie): array
    {
        $pageSize = max(1, $pageSize);
        $offset = max(0, (int)($cookie ?? 0));
        $page = array_slice($entries, $offset, $pageSize);
        $nextOffset = $offset + count($page);

        return [
            'entries' => $page,
            'cookie' => $nextOffset < count($entries) ? (string)$nextOffset : null,
            'has_more' => $nextOffset < count($entries),
        ];
    }

    private function extractOuFromDn(string $dn): string
    {
        if (preg_match('/^OU=([^,]+)/i', $dn, $matches)) {
            return $matches[1];
        }
        return '';
    }

    private function extractCnFromDn(string $dn): string
    {
        if (preg_match('/^CN=([^,]+)/i', $dn, $matches)) {
            return $matches[1];
        }
        return '';
    }

    private function seedEntriesFromDatabase(): void
    {
        $pdo = $this->database->getConnection();

        $deptStmt = $pdo->query("SELECT ad_dn, ad_object_guid FROM departments WHERE ad_dn IS NOT NULL OR ad_object_guid IS NOT NULL");
        foreach ($deptStmt->fetchAll() as $row) {
            if (empty($row['ad_dn'])) {
                continue;
            }

            $guid = GuidHelper::fromDatabase($row['ad_object_guid'] ?? null) ?: $this->generateGuid();
            $this->entries[] = [
                'dn' => $row['ad_dn'],
                'objectClass' => ['top', 'organizationalUnit'],
                'objectGUID' => $guid,
                'ou' => $this->extractOuFromDn($row['ad_dn']),
                'whenCreated' => date('YmdHis.0Z'),
                'whenChanged' => date('YmdHis.0Z'),
            ];
        }

        $userStmt = $pdo->query("SELECT e.ad_dn, e.ad_object_guid, e.employee_id, e.name, e.email, e.position, d.name AS department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.ad_dn IS NOT NULL OR e.ad_object_guid IS NOT NULL");
        foreach ($userStmt->fetchAll() as $row) {
            if (empty($row['ad_dn'])) {
                continue;
            }

            $guid = GuidHelper::fromDatabase($row['ad_object_guid'] ?? null) ?: $this->generateGuid();
            $this->entries[] = [
                'dn' => $row['ad_dn'],
                'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
                'objectGUID' => $guid,
                'cn' => $this->extractCnFromDn($row['ad_dn']) ?: $row['name'],
                'samAccountName' => $row['employee_id'],
                'userPrincipalName' => $row['email'],
                'mail' => $row['email'],
                'displayName' => $row['name'],
                'department' => $row['department_name'] ?? '',
                'title' => $row['position'] ?? '',
                'whenCreated' => date('YmdHis.0Z'),
                'whenChanged' => date('YmdHis.0Z'),
            ];
        }
    }
}
