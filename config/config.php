<?php

declare(strict_types=1);

use Dotenv\Dotenv;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/constants.php';

// Load environment variables
$dotenv = Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();

// Fallback to .env.example when no .env exists, so sample config still works
if (!file_exists(__DIR__ . '/../.env') && file_exists(__DIR__ . '/../.env.example')) {
    Dotenv::createImmutable(__DIR__ . '/..', '.env.example')->load();
}

// Resolve log files from the project root. Relative paths would otherwise
// follow the request cwd; PHP's built-in server uses public/ as that cwd.
$logFile = $_ENV['LOG_FILE'] ?? $_ENV['LOG_PATH'] ?? 'storage/logs/adis.log';
if ($logFile !== '' && $logFile[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $logFile)) {
    $logFile = dirname(__DIR__) . '/' . ltrim($logFile, '/');
}

// Configuration array
$config = [
    'database' => [
        'host' => $_ENV['DB_HOST'] ?? 'localhost',
        'port' => (int)($_ENV['DB_PORT'] ?? 3306),
        'name' => $_ENV['DB_NAME'] ?? $_ENV['DB_DATABASE'] ?? 'adis',
        'user' => $_ENV['DB_USER'] ?? $_ENV['DB_USERNAME'] ?? 'adis_user',
        'pass' => $_ENV['DB_PASS'] ?? $_ENV['DB_PASSWORD'] ?? 'adis_password',
        'charset' => $_ENV['DB_CHARSET'] ?? 'utf8mb4',
    ],
    'ldap' => [
        'host' => $_ENV['LDAP_HOST'] ?? 'dc01.company.local',
        'port' => (int)($_ENV['LDAP_PORT'] ?? 389),
        'use_ssl' => filter_var($_ENV['LDAP_USE_SSL'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'use_tls' => filter_var($_ENV['LDAP_USE_TLS'] ?? true, FILTER_VALIDATE_BOOLEAN),
        'tls_verify' => filter_var($_ENV['LDAP_TLS_VERIFY'] ?? true, FILTER_VALIDATE_BOOLEAN),
        'bind_dn' => $_ENV['LDAP_BIND_DN'] ?? 'CN=SyncUser,OU=ServiceAccounts,DC=company,DC=local',
        'bind_password' => $_ENV['LDAP_BIND_PASSWORD'] ?? 'sync_password',
        'base_dn' => $_ENV['LDAP_BASE_DN'] ?? 'DC=company,DC=local',
        'tmp_departments_ou' => $_ENV['LDAP_TMP_DEPARTMENTS_OU'] ?? 'OU=tmp-departments,DC=company,DC=local',
        'tmp_users_ou' => $_ENV['LDAP_TMP_USERS_OU'] ?? 'OU=tmp-users,DC=company,DC=local',
    ],
    'sync' => [
        'mode' => $_ENV['SYNC_MODE'] ?? SYNC_MODE_NORMAL,
        'chunk_size' => (int)($_ENV['SYNC_CHUNK_SIZE'] ?? $_ENV['CHUNK_MIN'] ?? SYNC_DEFAULT_CHUNK_SIZE),
        'user_page_size' => (int)($_ENV['SYNC_USER_PAGE_SIZE'] ?? SYNC_DEFAULT_USER_PAGE_SIZE),
        'ldap_page_size' => (int)($_ENV['SYNC_LDAP_PAGE_SIZE'] ?? SYNC_DEFAULT_LDAP_PAGE_SIZE),
        'tmp_retention_days' => (int)($_ENV['SYNC_TMP_RETENTION_DAYS'] ?? $_ENV['TMP_RETENTION_DAYS'] ?? SYNC_TMP_RETENTION_DAYS),
    ],
    'logging' => [
        'level' => $_ENV['LOG_LEVEL'] ?? LOG_LEVEL_INFO,
        'file' => $logFile,
    ],
    'password' => [
        'prefix' => $_ENV['PASSWORD_PREFIX'] ?? PASSWORD_DEFAULT_PREFIX,
        'suffix' => $_ENV['PASSWORD_SUFFIX'] ?? PASSWORD_DEFAULT_SUFFIX,
        'length' => (int)($_ENV['PASSWORD_LENGTH'] ?? PASSWORD_DEFAULT_LENGTH),
    ],
    'web' => [
        'user' => $_ENV['WEB_USER'] ?? 'admin',
        'password' => $_ENV['WEB_PASSWORD'] ?? '',
        'allow_mock' => filter_var($_ENV['WEB_ALLOW_MOCK'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ],
    'alerts' => [
        'webhook_url' => trim((string)($_ENV['ALERT_WEBHOOK_URL'] ?? '')),
        'mail_to' => trim((string)($_ENV['ALERT_MAIL_TO'] ?? '')),
        'mail_from' => trim((string)($_ENV['ALERT_MAIL_FROM'] ?? 'adis@localhost')),
        'file' => dirname(__DIR__) . '/storage/logs/last-sync-alert.json',
    ],
];

return new \Adis\Core\Config($config);
