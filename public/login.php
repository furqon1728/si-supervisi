<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';

$userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($userCount === 0) {
    header('Location: setup-admin.php');
    exit;
}

if (app_current_user() !== null) {
    $currentUser = app_require_auth();
    if ($currentUser['role'] === 'admin') {
        header('Location: admin/dashboard.php');
        exit;
    }
    if ($currentUser['role'] === 'supervisor') {
        header('Location: dashboard.php');
        exit;
    }
    if ($currentUser['role'] === 'principal') {
        header('Location: principal/dashboard.php');
        exit;
    }
    if ($currentUser['role'] === 'teacher') {
        header('Location: teacher/dashboard.php');
        exit;
    }

    app_logout_user();
}

$error = '';
$success = $_SESSION['login_success'] ?? '';
unset($_SESSION['login_success']);
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedUsername = $_POST['username'] ?? null;
    $password = $_POST['password'] ?? null;
    $csrfToken = $_POST['csrf_token'] ?? null;

    if (!app_verify_csrf_token($csrfToken)) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (
        !is_string($submittedUsername)
        || !is_string($password)
        || trim($submittedUsername) === ''
        || strlen(trim($submittedUsername)) > 80
        || $password === ''
    ) {
        $error = 'Nama pengguna atau kata sandi tidak valid.';
    } else {
        $username = trim($submittedUsername);
        $statement = $pdo->prepare(
            'SELECT id, name, username, password_hash, role
             FROM users
             WHERE username = :username AND is_active = 1
             LIMIT 1'
        );
        $statement->execute(['username' => $username]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password_hash'])) {
            if (!in_array($user['role'], ['admin', 'principal', 'supervisor', 'teacher'], true)) {
                $error = 'Role akun tidak dikenal. Silakan hubungi administrator.';
            } else {
                app_write_audit_log(
                    $pdo,
                    $user,
                    'auth.login',
                    'session',
                    null,
                    'Pengguna berhasil masuk.'
                );
                app_login_user($user);
                $destinations = [
                    'admin' => 'admin/dashboard.php',
                    'principal' => 'principal/dashboard.php',
                    'supervisor' => 'dashboard.php',
                    'teacher' => 'teacher/dashboard.php',
                ];
                header('Location: ' . $destinations[$user['role']]);
                exit;
            }
        } else {
            $error = 'Nama pengguna atau kata sandi tidak valid.';
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-page">
    <main class="auth-card">
        <div class="auth-brand">
            <img src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
        </div>
        <h1>SI-SUPERVISI</h1>
        <p class="auth-subtitle">Masuk ke Sistem Informasi Supervisi Pendidikan</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>
        <?php if (is_string($success) && $success !== ''): ?>
            <div class="alert alert-success" role="status">
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="post" action="login.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
            >

            <div class="mb-3">
                <label for="username" class="form-label">Nama pengguna</label>
                <input
                    type="text"
                    class="form-control"
                    id="username"
                    name="username"
                    value="<?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="username"
                    maxlength="80"
                    required
                    autofocus
                >
            </div>

            <div class="mb-4">
                <label for="password" class="form-label">Kata sandi</label>
                <input
                    type="password"
                    class="form-control"
                    id="password"
                    name="password"
                    autocomplete="current-password"
                    required
                >
            </div>

            <button type="submit" class="btn btn-success w-100">Masuk</button>
        </form>
    </main>
</body>
</html>
