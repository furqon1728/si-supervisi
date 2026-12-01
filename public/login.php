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
    <link rel="stylesheet" href="assets/css/style.css?v=password-toggle-hold-20261201">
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
                <div class="password-field">
                    <input
                        type="password"
                        class="form-control password-input"
                        id="password"
                        name="password"
                        autocomplete="current-password"
                        required
                    >
                    <button
                        type="button"
                        class="password-toggle"
                        id="toggle-password"
                        aria-controls="password"
                        aria-label="Tahan untuk melihat kata sandi"
                        aria-pressed="false"
                    >
                        <svg id="password-eye" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                            <path d="M16 8s-3-5.5-8-5.5S0 8 0 8s3 5.5 8 5.5S16 8 16 8ZM1.173 8a13.1 13.1 0 0 1 1.66-2.043C4.12 4.77 5.96 3.5 8 3.5s3.88 1.27 5.168 2.457A13.1 13.1 0 0 1 14.828 8a13.1 13.1 0 0 1-1.66 2.043C11.88 11.23 10.04 12.5 8 12.5s-3.88-1.27-5.168-2.457A13.1 13.1 0 0 1 1.172 8Z"/>
                            <path d="M8 5.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5ZM4.5 8a3.5 3.5 0 1 1 7 0 3.5 3.5 0 0 1-7 0Z"/>
                        </svg>
                        <svg id="password-eye-slash" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false" hidden>
                            <path d="m10.79 12.912-1.614-1.615A3.5 3.5 0 0 1 4.703 6.824L2.294 4.415C.938 5.363 0 6.5 0 6.5s3 5.5 8 5.5c1.01 0 1.94-.18 2.79-.5ZM5.21 3.088l1.614 1.615A3.5 3.5 0 0 1 11.297 9.176l2.409 2.409C15.062 10.637 16 9.5 16 9.5s-3-5.5-8-5.5c-1.01 0-1.94.18-2.79.5Z"/>
                            <path d="M13.646 14.354 1.646 2.354l.708-.708 12 12-.708.708Z"/>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-success w-100">Masuk</button>
        </form>
    </main>
    <script>
        const passwordInput = document.getElementById('password');
        const togglePasswordButton = document.getElementById('toggle-password');
        const passwordEye = document.getElementById('password-eye');
        const passwordEyeSlash = document.getElementById('password-eye-slash');

        const setPasswordVisibility = (isVisible) => {
            passwordInput.type = isVisible ? 'text' : 'password';
            togglePasswordButton.setAttribute('aria-pressed', String(isVisible));
            passwordEye.hidden = isVisible;
            passwordEyeSlash.hidden = !isVisible;
        };

        togglePasswordButton.addEventListener('pointerdown', (event) => {
            if (event.button !== 0) {
                return;
            }
            event.preventDefault();
            togglePasswordButton.setPointerCapture(event.pointerId);
            setPasswordVisibility(true);
        });
        togglePasswordButton.addEventListener('pointerup', () => setPasswordVisibility(false));
        togglePasswordButton.addEventListener('pointercancel', () => setPasswordVisibility(false));
        togglePasswordButton.addEventListener('lostpointercapture', () => setPasswordVisibility(false));
        togglePasswordButton.addEventListener('keydown', (event) => {
            if (event.key === ' ' || event.key === 'Enter') {
                event.preventDefault();
                setPasswordVisibility(true);
            }
        });
        togglePasswordButton.addEventListener('keyup', (event) => {
            if (event.key === ' ' || event.key === 'Enter') {
                setPasswordVisibility(false);
            }
        });
        togglePasswordButton.addEventListener('blur', () => setPasswordVisibility(false));
        window.addEventListener('blur', () => setPasswordVisibility(false));
    </script>
</body>
</html>
