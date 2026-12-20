<?php

declare(strict_types=1);

namespace Adis\Adapters;

use Adis\Core\Config;
use Adis\Core\Logger;
use Adis\Utils\DnHelper;
use Adis\Utils\GuidHelper;
use Laminas\Ldap\Collection;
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

        $this->applyTlsCertificateVerification($ldapConfig);

        $this->ldap = new Ldap($options);
    }

    private function applyTlsCertificateVerification(array $ldapConfig): void
    {
        if (!($ldapConfig['use_ssl'] || $ldapConfig['use_tls'])) {
            return;
        }

        if (!defined('LDAP_OPT_X_TLS_REQUIRE_CERT') || !defined('LDAP_OPT_X_TLS_DEMAND') || !defined('LDAP_OPT_X_TLS_NEVER')) {
            return;
        }

        $verify = (bool)($ldapConfig['tls_verify'] ?? true);
        $requireCert = $verify ? LDAP_OPT_X_TLS_DEMAND : LDAP_OPT_X_TLS_NEVER;
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $requireCert);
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
            if (!GuidHelper::isValidGuid($guid)) {
                return null;
            }

            $filter = sprintf('(objectGUID=%s)', GuidHelper::toLdapFilterAssertion($guid));
            $entries = $this->entriesToArray(
                $this->ldap->search($filter, null, Ldap::SEARCH_SCOPE_SUB, ['dn'])
            );

            if ($entries !== []) {
                return $entries[0]['dn'] ?? null;
            }
        } catch (LdapException $e) {
            $this->logger->warning('Failed to fetch DN by GUID', ['guid' => $guid, 'error' => $e->getMessage()]);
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

        try {
            $filter = sprintf(
                '(&(objectClass=user)(!(objectClass=computer))(sAMAccountName=%s))',
                DnHelper::escapeFilterValue($samAccountName)
            );
            $entries = $this->entriesToArray(
                $this->ldap->search($filter, null, Ldap::SEARCH_SCOPE_SUB, ['dn'])
            );

            if ($entries !== []) {
                return $entries[0]['dn'] ?? null;
            }
        } catch (LdapException $e) {
            $this->logger->warning('Failed to fetch DN by sAMAccountName', [
                'samAccountName' => $samAccountName,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function fetchEntry(string $dn, array $attributes = []): ?array
    {
        $this->ensureConnected();

        try {
            $entry = $this->ldap->getEntry($dn, $attributes);
            if (!$entry) {
                return null;
            }

            $entry['dn'] = $entry['dn'] ?? $dn;
            if (isset($entry['objectguid'][0])) {
                $entry['objectGUID'] = $this->unpackGuid($entry['objectguid'][0]);
                unset($entry['objectguid']);
            }

            return $this->normalizeEntryAttributes($entry);
        } catch (LdapException $e) {
            $this->logger->warning('Failed to fetch entry by DN', ['dn' => $dn, 'error' => $e->getMessage()]);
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

        $password = $attributes['unicodePwd'] ?? null;
        unset($attributes['unicodePwd'], $attributes['userAccountControl'], $attributes['pwdLastSet']);

        if ($password !== null && !$this->canSetUnicodePassword()) {
            $this->logger->error('User creation requires LDAPS or StartTLS before unicodePwd can be set', [
                'dn' => $dn,
                'use_ssl' => (bool)$this->config->get('ldap.use_ssl', false),
                'use_tls' => (bool)$this->config->get('ldap.use_tls', false),
            ]);
            return false;
        }

        $entry = array_merge([
            'objectClass' => ['top', 'person', 'organizationalPerson', 'user'],
            'cn' => $this->extractCnFromDn($dn),
            'samAccountName' => $attributes['samAccountName'] ?? $this->extractCnFromDn($dn),
            'userAccountControl' => '514', // Disabled normal account until password is set
        ], $attributes);

        try {
            $this->ldap->add($dn, $entry);
        } catch (LdapException $e) {
            $this->logger->error('User creation failed', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }

        if ($password !== null) {
            try {
                $this->ldap->update($dn, ['unicodePwd' => $password]);
            } catch (LdapException $e) {
                $this->logger->error('Failed to set unicodePwd; LDAPS or StartTLS is required', [
                    'dn' => $dn,
                    'error' => $e->getMessage(),
                ]);
                return false;
            }
        }

        try {
            $this->ldap->update($dn, [
                'userAccountControl' => '512',
                'pwdLastSet' => '0',
            ]);
            $this->logger->info('User created', ['dn' => $dn]);
            return true;
        } catch (LdapException $e) {
            $this->logger->error('User enable failed after password set', ['dn' => $dn, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function canSetUnicodePassword(): bool
    {
        return (bool)$this->config->get('ldap.use_ssl', false)
            || (bool)$this->config->get('ldap.use_tls', false);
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
            // Laminas move() expects the full destination DN, not parent + RDN.
            $newDn = $newRdn . ',' . $newParentDn;
            $this->ldap->move($dn, $newDn, false);
            $this->logger->info('Entry moved', ['dn' => $dn, 'newDn' => $newDn]);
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
            // Laminas rename() expects the full destination DN, not only the new RDN.
            $parts = explode(',', $dn, 2);
            if (!isset($parts[1]) || $parts[1] === '') {
                $this->logger->error('Entry rename failed', ['dn' => $dn, 'error' => 'Parent DN is missing']);
                return false;
            }

            $newDn = $newRdn . ',' . $parts[1];
            $this->ldap->rename($dn, $newDn, false);
            $this->logger->info('Entry renamed', ['dn' => $dn, 'newDn' => $newDn]);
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

    private function processEntries(Collection|array $entries): array
    {
        $processed = [];
        foreach ($this->entriesToArray($entries) as $entry) {
            if (isset($entry['objectguid'])) {
                $entry['objectGUID'] = $this->unpackGuid($entry['objectguid'][0]);
                unset($entry['objectguid']);
            }

            $entry = $this->normalizeEntryAttributes($entry);
            $processed[] = $entry;
        }
        return $processed;
    }

    private function entriesToArray(Collection|array $entries): array
    {
        if ($entries instanceof Collection) {
            return $entries->toArray();
        }

        return $entries;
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
            'useraccountcontrol' => 'userAccountControl',
            'pwdlastset' => 'pwdLastSet',
        ];

        foreach ($aliases as $source => $target) {
            if (array_key_exists($source, $entry) && !array_key_exists($target, $entry)) {
                $entry[$target] = $entry[$source];
            }
        }

        foreach (['cn', 'samAccountName', 'userPrincipalName', 'mail', 'displayName', 'department', 'title', 'dn', 'userAccountControl', 'useraccountcontrol', 'pwdLastSet', 'pwdlastset'] as $attr) {
            if (isset($entry[$attr]) && is_array($entry[$attr]) && array_key_exists(0, $entry[$attr])) {
                $entry[$attr] = $entry[$attr][0];
            }
        }

        return $entry;
    }

    private function unpackGuid(string $packedGuid): string
    {
        return GuidHelper::unpackGuid($packedGuid);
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
