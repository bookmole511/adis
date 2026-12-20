<?php

declare(strict_types=1);

namespace Adis\Utils;

final class DnHelper
{
    public static function escapeRdnValue(string $value): string
    {
        if (function_exists('ldap_escape') && defined('LDAP_ESCAPE_DN')) {
            return ldap_escape($value, '', LDAP_ESCAPE_DN);
        }

        $escaped = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            $ord = ord($char);

            if ($i === 0 && ($char === ' ' || $char === '#')) {
                $escaped .= '\\' . $char;
                continue;
            }

            if ($i === $length - 1 && $char === ' ') {
                $escaped .= '\\ ';
                continue;
            }

            if (str_contains(',+"\\<>;', $char) || $ord < 32) {
                $escaped .= sprintf('\\%02X', $ord);
                continue;
            }

            $escaped .= $char;
        }

        return $escaped;
    }

    public static function escapeFilterValue(string $value): string
    {
        if (function_exists('ldap_escape') && defined('LDAP_ESCAPE_FILTER')) {
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }

        $escaped = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if (str_contains('\\*() ', $char) || ord($char) < 32) {
                $escaped .= sprintf('\\%02x', ord($char));
                continue;
            }
            $escaped .= $char;
        }

        return $escaped;
    }

    public static function domainFromBaseDn(string $baseDn): string
    {
        $parts = [];
        foreach (explode(',', $baseDn) as $part) {
            $part = trim($part);
            if (stripos($part, 'DC=') === 0) {
                $parts[] = substr($part, 3);
            }
        }

        return $parts !== [] ? implode('.', $parts) : 'local';
    }
}
