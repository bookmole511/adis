<?php

declare(strict_types=1);

namespace Adis\Utils;

final class GuidHelper
{
    /**
     * Convert an AD objectGUID (mixed-endian binary) to a 32-char UUID hex string.
     */
    public static function unpackGuid(string $packedGuid): string
    {
        if (strlen($packedGuid) === 32 && ctype_xdigit($packedGuid)) {
            $packedGuid = hex2bin($packedGuid) ?: '';
        }

        if (strlen($packedGuid) !== 16) {
            return strtolower($packedGuid);
        }

        return self::swapMixedEndian(bin2hex($packedGuid));
    }

    /**
     * Convert a UUID hex/string GUID to AD objectGUID mixed-endian binary.
     */
    public static function packGuid(string $guid): string
    {
        $normalized = self::normalizeGuid($guid);
        if ($normalized === null) {
            throw new \InvalidArgumentException('Invalid GUID format');
        }

        $packed = hex2bin(self::swapMixedEndian($normalized));
        if ($packed === false) {
            throw new \InvalidArgumentException('Invalid GUID format');
        }

        return $packed;
    }

    /**
     * Normalize a GUID to lowercase 32-char hex without hyphens.
     */
    public static function normalizeGuid(?string $guid): ?string
    {
        if ($guid === null) {
            return null;
        }

        $guid = strtolower(str_replace(['-', '{', '}', ' '], '', trim($guid)));
        if ($guid === '' || preg_match('/^[0-9a-f]{32}$/', $guid) !== 1) {
            return null;
        }

        return $guid;
    }

    /**
     * Read a BINARY(16) or HEX GUID from MariaDB into the application UUID hex form.
     * Stored bytes are AD mixed-endian objectGUID values.
     */
    public static function fromDatabase(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            $value = (string)$value;
        }

        if (strlen($value) === 16) {
            return self::unpackGuid($value);
        }

        if (preg_match('/^[0-9a-f]{32}$/i', $value) === 1) {
            $binary = hex2bin($value);
            return $binary === false ? null : self::unpackGuid($binary);
        }

        return self::normalizeGuid($value);
    }

    /**
     * Convert an application GUID to the 32-char HEX of AD mixed-endian bytes for UNHEX().
     */
    public static function toDatabaseHex(?string $guid): ?string
    {
        $normalized = self::normalizeGuid($guid);
        if ($normalized === null) {
            return null;
        }

        return bin2hex(self::packGuid($normalized));
    }

    /**
     * Escape a binary LDAP filter assertion value as \HH sequences (RFC 4515).
     */
    public static function escapeLdapFilterValue(string $value): string
    {
        $escaped = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $escaped .= sprintf('\\%02x', ord($value[$i]));
        }

        return $escaped;
    }

    /**
     * Build an escaped objectGUID assertion value for LDAP filters.
     */
    public static function toLdapFilterAssertion(string $guid): string
    {
        return self::escapeLdapFilterValue(self::packGuid($guid));
    }

    /**
     * GUID가 유효한 형식인지 검증
     */
    public static function isValidGuid(string $guid): bool
    {
        return self::normalizeGuid($guid) !== null;
    }

    /**
     * GUID를 표준 형식으로 포맷팅
     */
    public static function formatGuid(string $guid): string
    {
        $normalized = self::normalizeGuid($guid);
        if ($normalized === null) {
            return strtolower($guid);
        }

        return substr($normalized, 0, 8) . '-' .
               substr($normalized, 8, 4) . '-' .
               substr($normalized, 12, 4) . '-' .
               substr($normalized, 16, 4) . '-' .
               substr($normalized, 20, 12);
    }

    /**
     * 랜덤 GUID 생성 (테스트용)
     */
    public static function generateRandomGuid(): string
    {
        return sprintf(
            '%04x%04x%04x%04x%04x%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }

    /**
     * AD objectGUID stores Data1/Data2/Data3 little-endian and Data4 big-endian.
     */
    private static function swapMixedEndian(string $hex32): string
    {
        $hex32 = strtolower($hex32);

        return substr($hex32, 6, 2) . substr($hex32, 4, 2) . substr($hex32, 2, 2) . substr($hex32, 0, 2)
            . substr($hex32, 10, 2) . substr($hex32, 8, 2)
            . substr($hex32, 14, 2) . substr($hex32, 12, 2)
            . substr($hex32, 16);
    }
}
