<?php

declare(strict_types=1);

use Adis\Core\Config;

function adis_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $sessionDir = dirname(__DIR__) . '/storage/sessions';
    if (!is_dir($sessionDir)) {
        mkdir($sessionDir, 0770, true);
    }
    session_save_path($sessionDir);

    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

function adis_csrf_token(): string
{
    adis_start_session();

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function adis_csrf_is_valid(?string $token): bool
{
    adis_start_session();
    $expected = $_SESSION['csrf_token'] ?? '';

    return is_string($token) && $expected !== '' && hash_equals($expected, $token);
}

function adis_web_credentials_configured(Config $config): bool
{
    return (string)$config->get('web.password', '') !== '';
}

function adis_is_logged_in(): bool
{
    adis_start_session();
    return !empty($_SESSION['adis_authenticated']);
}

function adis_attempt_login(Config $config, string $user, string $password): bool
{
    $expectedUser = (string)$config->get('web.user', 'admin');
    $expectedPassword = (string)$config->get('web.password', '');

    if ($expectedPassword === '') {
        return false;
    }

    $userOk = hash_equals($expectedUser, $user);
    $passwordOk = hash_equals($expectedPassword, $password);

    if (!$userOk || !$passwordOk) {
        return false;
    }

    adis_start_session();
    session_regenerate_id(true);
    $_SESSION['adis_authenticated'] = true;
    $_SESSION['adis_user'] = $expectedUser;
    adis_csrf_token();

    return true;
}

function adis_logout(): void
{
    adis_start_session();
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
    }

    session_destroy();
}

function adis_handle_login_post(Config $config): ?string
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return null;
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'logout') {
        if (!adis_csrf_is_valid($_POST['csrf_token'] ?? null)) {
            return '요청이 유효하지 않습니다.';
        }
        adis_logout();
        header('Location: index.php');
        exit;
    }

    if ($action !== 'login') {
        return null;
    }

    if (!adis_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        return '요청이 유효하지 않습니다.';
    }

    $user = (string)($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if (!adis_attempt_login($config, $user, $password)) {
        return '로그인에 실패했습니다.';
    }

    header('Location: index.php');
    exit;
}

function adis_require_web_login(Config $config): void
{
    adis_start_session();

    if (!adis_web_credentials_configured($config)) {
        http_response_code(503);
        echo '웹 인증이 설정되지 않았습니다. WEB_PASSWORD를 설정하세요.';
        exit;
    }

    if (!adis_is_logged_in()) {
        header('Location: index.php');
        exit;
    }
}

function adis_require_web_api_auth(Config $config): void
{
    adis_start_session();
    header('Content-Type: application/json');

    if (!adis_web_credentials_configured($config)) {
        http_response_code(503);
        echo json_encode(['error' => 'Web authentication is not configured', 'status' => 'failed']);
        exit;
    }

    if (!adis_is_logged_in()) {
        http_response_code(401);
        echo json_encode(['error' => 'Authentication required', 'status' => 'failed']);
        exit;
    }
}
