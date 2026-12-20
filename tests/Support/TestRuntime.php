<?php

declare(strict_types=1);

namespace Adis\Tests\Support;

use Adis\Core\Config;
use Adis\Core\Database;
use Adis\Core\Logger;

final class TestRuntime
{
    public static function config(array $overrides = []): Config
    {
        $logFile = sys_get_temp_dir() . '/adis-phpunit.log';
        $project = self::projectConfig()->all();
        $base = [
            'database' => $project['database'] ?? [],
            'ldap' => [
                'base_dn' => 'DC=company,DC=local',
                'tmp_departments_ou' => 'OU=tmp-departments,DC=company,DC=local',
                'tmp_users_ou' => 'OU=tmp-users,DC=company,DC=local',
            ],
            'sync' => [
                'mode' => 'mock',
                'chunk_size' => 50,
                'user_page_size' => 100,
                'ldap_page_size' => 50,
                'tmp_retention_days' => 7,
            ],
            'logging' => [
                'level' => 'ERROR',
                'file' => $logFile,
            ],
            'password' => [
                'prefix' => 'Temp@',
                'suffix' => '2024!',
                'length' => 12,
            ],
            'web' => [
                'user' => 'admin',
                'password' => 'test',
                'allow_mock' => true,
            ],
            'alerts' => [
                'webhook_url' => '',
                'mail_to' => '',
                'mail_from' => 'adis@localhost',
                'file' => sys_get_temp_dir() . '/adis-phpunit-alert.json',
            ],
        ];

        return new Config(array_replace_recursive($base, $overrides));
    }

    public static function logger(?Config $config = null): Logger
    {
        return new Logger($config ?? self::config());
    }

    public static function projectConfig(): Config
    {
        /** @var Config $config */
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        return $config;
    }

    public static function database(?Config $config = null): Database
    {
        return new Database($config ?? self::projectConfig());
    }

    public static function databaseAvailable(): bool
    {
        try {
            self::database()->getConnection()->query('SELECT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
