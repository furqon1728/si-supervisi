<?php

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');

    $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function app_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function app_verify_csrf_token($token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function app_current_user(): ?array
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }

    return $_SESSION['user'];
}

function app_user_is_supervisory_role(array $user): bool
{
    return in_array($user['role'] ?? '', ['supervisor', 'principal'], true);
}

function app_public_path(string $path): string
{
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $publicMarker = '/public/';
    $publicPosition = strpos($scriptName, $publicMarker);
    $publicBase = $publicPosition === false
        ? ''
        : substr($scriptName, 0, $publicPosition + strlen('/public'));

    return $publicBase . '/' . ltrim($path, '/');
}

function app_principal_navigation_items(array $user): string
{
    if (($user['role'] ?? '') !== 'principal') {
        return '';
    }

    $dashboardPath = htmlspecialchars(app_public_path('principal/dashboard.php'), ENT_QUOTES, 'UTF-8');
    $assignmentsPath = htmlspecialchars(app_public_path('principal/assignments.php'), ENT_QUOTES, 'UTF-8');

    return '<li><a href="' . $dashboardPath . '"><i class="fas fa-gauge"></i>Ringkasan Kepala Sekolah</a></li>'
        . '<li><a href="' . $assignmentsPath . '"><i class="fas fa-people-arrows-left-right"></i>Penugasan Supervisor</a></li>';
}

function app_user_avatar(array $user): string
{
    $userId = (int) ($user['id'] ?? 0);
    if ($userId > 0 && !empty($user['photo_path'])) {
        $src = htmlspecialchars(
            app_public_path('user-media.php?user_id=' . $userId . '&type=photo'),
            ENT_QUOTES,
            'UTF-8'
        );
        return '<img class="user-avatar" src="' . $src . '" alt="" aria-hidden="true">';
    }

    $icon = ($user['role'] ?? '') === 'admin' ? 'fa-user-gear' : 'fa-user';
    return '<span class="user-avatar" aria-hidden="true"><i class="fas ' . $icon . '"></i></span>';
}

function app_require_auth(): array
{
    $user = app_current_user();

    if ($user === null) {
        header('Location: ' . app_public_path('login.php'));
        exit;
    }

    global $pdo;
    require_once __DIR__ . '/db.php';

    $statement = $pdo->prepare(
        'SELECT id, name, username, role, photo_path
         FROM users
         WHERE id = :id AND is_active = 1
         LIMIT 1'
    );
    $statement->execute(['id' => $user['id']]);
    $activeUser = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$activeUser) {
        app_logout_user();
        header('Location: ' . app_public_path('login.php'));
        exit;
    }

    $_SESSION['user'] = [
        'id' => (int) $activeUser['id'],
        'name' => (string) $activeUser['name'],
        'username' => (string) $activeUser['username'],
        'role' => (string) $activeUser['role'],
        'photo_path' => $activeUser['photo_path'],
    ];

    return $_SESSION['user'];
}

function app_require_roles(array $allowedRoles): array
{
    $user = app_require_auth();

    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('Anda tidak memiliki izin untuk mengakses halaman ini.');
    }

    if ($user['role'] === 'admin') {
        global $pdo;
        $allowedDuringSchoolSetup = ['school-settings.php', 'school_settings.php'];
        $currentScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (
            !in_array($currentScript, $allowedDuringSchoolSetup, true)
            && !app_admin_school_setup_is_complete($pdo)
        ) {
            $_SESSION['admin_school_setup_flash'] = [
                'type' => 'info',
                'message' => 'Sebelum menggunakan fitur admin lainnya, lengkapi dan simpan nama sekolah serta nama kepala sekolah di Data Sekolah.',
            ];
            header('Location: ' . app_public_path('admin/school-settings.php'));
            exit;
        }
    }

    return $user;
}

function app_admin_school_setup_is_complete(PDO $pdo): bool
{
    $settings = $pdo->query(
        'SELECT school_name, principal_name, updated_by_user_id
         FROM school_settings
         WHERE id = 1
         LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    return $settings !== false
        && trim((string) ($settings['school_name'] ?? '')) !== ''
        && trim((string) ($settings['principal_name'] ?? '')) !== ''
        && (int) ($settings['updated_by_user_id'] ?? 0) > 0;
}

function app_login_user(array $user): void
{
    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);

    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'name' => (string) $user['name'],
        'username' => (string) $user['username'],
        'role' => (string) $user['role'],
    ];
}

function app_logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}
