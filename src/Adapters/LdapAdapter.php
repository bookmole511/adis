<?php

declare(strict_types=1);

namespace Adis\Adapters;

use Adis\Core\Config;
use Adis\Core\Logger;
use Laminas\Ldap\Ldap;
use Laminas\Ldap\Exception\LdapException;

final class LdapAdapter implements LdapAdapterInterface
{
    private Ldap $ldap;
    private Config $config;
    private Logger $logger;
    private bool $connected = false;

    public function __construct(Config $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;

        $ldapConfig = $config->get('ldap');
        $options = [
            'host' => $ldapConfig['host'],
            'port' => $ldapConfig['port'],
            'useSsl' => $ldapConfig['use_ssl'],
            'useStartTls' => $ldapConfig['use_tls'],
            'username' => $ldapConfig['bind_dn'],
            'password' => $ldapConfig['bind_password'],
            'baseDn' => $ldapConfig['base_dn'],
            'accountCanonicalForm' => 3, // LDAP_DN_FORMAT
            'accountDomainName' => null,
            'accountDomainNameShort' => null,
        ];

        $this->ldap = new Ldap($options);
    }

    public function connectAndBind(): void
    {
        if ($this->connected) {
            return;
        }

        try {
            $this->ldap->bind();
            $this->connected = true;
            $this->logger->info('LDAP connection established');
        } catch (LdapException $e) {
            $this->logger->error('LDAP connection failed', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function disconnect(): void
    {
        if (!$this->connected) {
            return;
        }

        try {
            $this->ldap->disconnect();
            $this->connected = false;
            $this->logger->info('LDAP connection closed');
        } catch (LdapException $e) {
            $this->logger->warning('LDAP disconnect warning', ['error' => $e->getMessage()]);
        }
    }

    public function fetchGuidByDn(string $dn): ?string
    {
        $this->ensureConnected();

        try {
            $entry = $this->ldap->getEntry($dn, ['objectGUID']);
            if ($entry && isset($entry['objectguid'])) {
                return $this->unpackGuid($entry['objectguid'][0]);
            }
        } catch (LdapException $e) {
            $this->logger->warning('Failed to fetch GUID by DN', ['dn' => $dn, 'error' => $e->getMessage()]);
        }

        return null;
    }

    public function fetchDnByGuid(string $guid): ?string
    {
        $this->ensureConnected();

        try {
            $filter = sprintf('(objectGUID=%s)', $this->packGuid($guid));
            $entries = $this->ldap->search($filter, null, Ldap::SEARCH_SCOPE_SUB, ['dn']);

            if (!empty($entries)) {
                return $entries[0]['dn'];
            }
        } catch (LdapException $e) {
            $this->logger->warning('Failed to fetch DN by GUID', ['guid' => $guid, 'error' => $e->getMessage()]);
        }

        return null;
    }

    public function searchOuBasic(string $baseDn, array $attributes = []): array
    {
        $this->ensureConnected();

        $defaultAttrs = ['ou', 'objectGUID'];
        $attributes = array_merge($defaultAttrs, $attributes);

        try {
            $filter = '(objectClass=organizationalUnit)';
            $entries = $this->ldap->search($filter, $baseDn, Ldap::SEARCH_SCOPE_SUB, $attributes);

            return $this->processEntries($entries);
        } catch (LdapException $e) {
            $this->logger->error('OU basic search failed', ['baseDn' => $baseDn, 'error' => $e->getMessage()]);
            return [];
        }
    }

    public function searchUsersBasic(string $baseDn, array $attributes = []): array
    {
        $this->ensureConnected();

        $defaultAttrs = ['cn', 'samAccountName', 'objectGUID'];
        $attributes = array_merge($defaultAttrs, $attributes);

        try {
            $filter = '(&(objectClass=user)(!(objectClass=computer)))';
            $entries = $this->ldap->search($filter, $baseDn, Ldap::SEARCH_SCOPE_SUB, $attributes);

            return $this->processEntries($entries);
        } catch (LdapException $e) {
            $this->logger->error('User basic search failed', ['baseDn' => $baseDn, 'error' => $e->getMessage()]);
            return [];
        }
    }

    public function searchOuFull(string $baseDn, array $attributes = []): array
    {
        return $this->collectPagedResults(fn (?string $cookie) => $this->searchOuFullPaged($baseDn, $this->getDefaultLdapPageSize(), $cookie, $attributes));
    }

    public function searchOuFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array
    {
        $defaultAttrs = ['ou', 'objectGUID', 'whenCreated', 'whenChanged', 'description'];
        return $this->pagedSearch('(objectClass=organizationalUnit)', $baseDn, array_merge($defaultAttrs, $attributes), $pageSize, $cookie);
    }

    public function searchUsersFull(string $baseDn, array $attributes = []): array
    {
        return $this->collectPagedResults(fn (?string $cookie) => $this->searchUsersFullPaged($baseDn, $this->getDefaultLdapPageSize(), $cookie, $attributes));
    }

    public function searchUsersFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array
    {
        $defaultAttrs = ['cn', 'samAccountName', 'objectGUID', 'whenCreated', 'whenChanged', 'department', 'title', 'mail', 'displayName', 'userPrincipalName'];
        return $this->pagedSearch('(&(objectClass=user)(!(objectClass=computer)))', $baseDn, array_merge($defaultAttrs, $attributes), $pageSize, $cookie);
    }

    public function createOu(string $dn, array $attributes = []): bool
    {
        $this->ensureConnected();

        $entry = array_merge([
            'objectClass' => ['top', 'organizationalUnit'],
            'ou' => $this->extractOuFromDn($dn),
        ], $attributes);

        try {
            $this->ldap->add($dn, $entry);
            $this->logger->info('OU created', ['dn' => $dn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('OU creation failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function createUser(string $dn, array $attributes = []): bool
    {
        $this->ensureConnected();

        $entry = array_merge([
            'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
            'cn' => $this->extractCnFromDn($dn),
            'samAccountName' => $attributes['samAccountName'] ?? $this->extractCnFromDn($dn),
            'userAccountControl' => '512', // Normal account
        ], $attributes);

        try {
            $this->ldap->add($dn, $entry);
            $this->logger->info('User created', ['dn' => $dn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('User creation failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function updateEntry(string $dn, array $attributes): bool
    {
        $this->ensureConnected();

        try {
            $this->ldap->update($dn, $attributes);
            $this->logger->info('Entry updated', ['dn' => $dn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('Entry update failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function deleteEntry(string $dn): bool
    {
        $this->ensureConnected();

        try {
            $this->ldap->delete($dn);
            $this->logger->info('Entry deleted', ['dn' => $dn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('Entry deletion failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function moveEntry(string $dn, string $newParentDn, string $newRdn): bool
    {
        $this->ensureConnected();

        try {
            $this->ldap->move($dn, $newParentDn, $newRdn, false);
            $this->logger->info('Entry moved', ['dn' => $dn, 'newParent' => $newParentDn, 'newRdn' => $newRdn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('Entry move failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function renameEntry(string $dn, string $newRdn): bool
    {
        $this->ensureConnected();

        try {
            $this->ldap->rename($dn, $newRdn, null, false);
            $this->logger->info('Entry renamed', ['dn' => $dn, 'newRdn' => $newRdn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('Entry rename failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function ensureConnected(): void
    {
        if (!$this->connected) {
            $this->connectAndBind();
        }
    }

    private function processEntries(array $entries): array
    {
        $processed = [];
        foreach ($entries as $entry) {
            if (isset($entry['objectguid'])) {
                $entry['objectGUID'] = $this->unpackGuid($entry['objectguid'][0]);
                unset($entry['objectguid']);
            }

            $entry = $this->normalizeEntryAttributes($entry);
            $processed[] = $entry;
        }
        return $processed;
    }

    private function collectPagedResults(callable $searchPage): array
    {
        $allEntries = [];
        $cookie = null;

        do {
            $page = $searchPage($cookie);
            $allEntries = array_merge($allEntries, $page['entries']);
            $cookie = $page['cookie'];
        } while ($page['has_more']);

        return $allEntries;
    }

    private function pagedSearch(string $filter, string $baseDn, array $attributes, int $pageSize, ?string $cookie): array
    {
        $this->ensureConnected();

        $pageSize = max(1, $pageSize);
        $cookie = $cookie ?? '';

        try {
            $resource = $this->ldap->getResource();
            $controls = [[
                'oid' => LDAP_CONTROL_PAGEDRESULTS,
                'value' => [
                    'size' => $pageSize,
                    'cookie' => $cookie,
                ],
            ]];

            $result = ldap_search($resource, $baseDn, $filter, $attributes, 0, 0, -1, LDAP_DEREF_NEVER, $controls);
            if ($result === false) {
                throw new \RuntimeException(ldap_error($resource));
            }

            $entries = ldap_get_entries($resource, $result);
            $responseControls = [];
            ldap_parse_result($resource, $result, $errCode, $matchedDn, $errorMessage, $referrals, $responseControls);

            $nextCookie = $responseControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';

            return [
                'entries' => $this->processRawEntries($entries),
                'cookie' => $nextCookie !== '' ? $nextCookie : null,
                'has_more' => $nextCookie !== '',
            ];
        } catch (\Throwable $e) {
            $this->logger->error('LDAP paged search failed', [
                'baseDn' => $baseDn,
                'filter' => $filter,
                'page_size' => $pageSize,
                'error' => $e->getMessage(),
            ]);

            return [
                'entries' => [],
                'cookie' => null,
                'has_more' => false,
            ];
        }
    }

    private function processRawEntries(array $entries): array
    {
        $processed = [];
        $count = (int)($entries['count'] ?? 0);

        for ($i = 0; $i < $count; $i++) {
            $entry = ['dn' => $entries[$i]['dn'] ?? ''];

            foreach ($entries[$i] as $name => $value) {
                if (is_int($name) || $name === 'count' || $name === 'dn') {
                    continue;
                }

                $entry[$name] = $value;
            }

            if (isset($entry['objectguid'][0])) {
                $entry['objectGUID'] = $this->unpackGuid($entry['objectguid'][0]);
                unset($entry['objectguid']);
            }

            $processed[] = $this->normalizeEntryAttributes($entry);
        }

        return $processed;
    }

    private function getDefaultLdapPageSize(): int
    {
        return max(1, (int)$this->config->get('sync.ldap_page_size', 1000));
    }

    private function normalizeEntryAttributes(array $entry): array
    {
        $aliases = [
            'displayname' => 'displayName',
            'samaccountname' => 'samAccountName',
            'userprincipalname' => 'userPrincipalName',
        ];

        foreach ($aliases as $source => $target) {
            if (array_key_exists($source, $entry) && !array_key_exists($target, $entry)) {
                $entry[$target] = $entry[$source];
            }
        }

        foreach (['cn', 'samAccountName', 'userPrincipalName', 'mail', 'displayName', 'department', 'title', 'dn'] as $attr) {
            if (isset($entry[$attr]) && is_array($entry[$attr]) && array_key_exists(0, $entry[$attr])) {
                $entry[$attr] = $entry[$attr][0];
            }
        }

        return $entry;
    }

    private function packGuid(string $guid): string
    {
        return pack('H*', $guid);
    }

    private function unpackGuid(string $packedGuid): string
    {
        return unpack('H*', $packedGuid)[1];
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
}
