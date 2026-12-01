<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';

$currentUser = app_require_auth();
$dashboardPaths = [
    'admin' => 'admin/dashboard.php',
    'principal' => 'principal/dashboard.php',
    'supervisor' => 'dashboard.php',
    'teacher' => 'teacher/dashboard.php',
];
$dashboardPath = $dashboardPaths[$currentUser['role']] ?? 'login.php';
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = $_POST['current_password'] ?? null;
    $newPassword = $_POST['new_password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;

    if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (
        !is_string($currentPassword)
        || !is_string($newPassword)
        || !is_string($passwordConfirmation)
    ) {
        $error = 'Data formulir tidak valid.';
    } elseif (strlen($newPassword) < 12) {
        $error = 'Kata sandi baru harus memiliki minimal 12 karakter.';
    } elseif ($newPassword !== $passwordConfirmation) {
        $error = 'Konfirmasi kata sandi baru tidak cocok.';
    } else {
        $statement = $pdo->prepare(
            'SELECT password_hash
             FROM users
             WHERE id = :id AND is_active = 1
             LIMIT 1'
        );
        $statement->execute(['id' => $currentUser['id']]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($currentPassword, $user['password_hash'])) {
            $error = 'Kata sandi saat ini tidak sesuai.';
        } elseif (password_verify($newPassword, $user['password_hash'])) {
            $error = 'Kata sandi baru harus berbeda dari kata sandi saat ini.';
        } else {
            $statement = $pdo->prepare(
                'UPDATE users
                 SET password_hash = :password_hash
                 WHERE id = :id AND is_active = 1'
            );
            $statement->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $currentUser['id'],
            ]);

            session_regenerate_id(true);
            $success = 'Kata sandi berhasil diubah.';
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
    <title>Ubah Kata Sandi | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-page">
    <main class="auth-card">
        <div class="auth-brand">
            <img src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
        </div>
        <h1>Ubah Kata Sandi</h1>
        <p class="auth-subtitle">
            Akun: <?= htmlspecialchars($currentUser['username'], ENT_QUOTES, 'UTF-8') ?>
        </p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="status">
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="post" action="change-password.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
            >

            <div class="mb-3">
                <label for="current_password" class="form-label">Kata sandi saat ini</label>
                <input
                    type="password"
                    class="form-control"
                    id="current_password"
                    name="current_password"
                    autocomplete="current-password"
                    required
                >
            </div>

            <div class="mb-3">
                <label for="new_password" class="form-label">Kata sandi baru</label>
                <input
                    type="password"
                    class="form-control"
                    id="new_password"
                    name="new_password"
                    minlength="12"
                    autocomplete="new-password"
                    required
                >
                <div class="form-text">Gunakan minimal 12 karakter.</div>
            </div>

            <div class="mb-4">
                <label for="password_confirmation" class="form-label">Ulangi kata sandi baru</label>
                <input
                    type="password"
                    class="form-control"
                    id="password_confirmation"
                    name="password_confirmation"
                    minlength="12"
                    autocomplete="new-password"
                    required
                >
            </div>

            <button type="submit" class="btn btn-success w-100">Simpan kata sandi baru</button>
        </form>

        <a class="btn btn-link mt-3 w-100" href="<?= htmlspecialchars($dashboardPath, ENT_QUOTES, 'UTF-8') ?>">Kembali ke dashboard</a>
    </main>
</body>
</html>
