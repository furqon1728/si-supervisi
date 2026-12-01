<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$setupToken = $appLocalConfig['setup_token'] ?? null;
$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
$isLocalRequest = in_array($remoteAddress, ['127.0.0.1', '::1'], true);
$setupTokenRequired = !$isLocalRequest;
$setupTokenConfigured = !$setupTokenRequired
    || (is_string($setupToken) && strlen($setupToken) >= 32);
$userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$setupComplete = $userCount > 0;
if ($setupComplete) {
    http_response_code(409);
}

$error = '';
$name = 'Administrator';
$username = 'admin';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$setupComplete) {
    $submittedToken = $_POST['setup_token'] ?? null;
    $submittedName = $_POST['name'] ?? null;
    $submittedUsername = $_POST['username'] ?? null;
    $password = $_POST['password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;

    if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($setupTokenRequired && !$setupTokenConfigured) {
        http_response_code(503);
        $error = 'Token setup belum dikonfigurasi untuk akses non-lokal. Atur token di includes/local_config.php terlebih dahulu.';
    } elseif ($setupTokenRequired && (
        !is_string($submittedToken)
        || !hash_equals($setupToken, $submittedToken)
    )) {
        http_response_code(403);
        $error = 'Token setup tidak valid.';
    } elseif (
        !is_string($submittedName)
        || !is_string($submittedUsername)
        || !is_string($password)
        || !is_string($passwordConfirmation)
    ) {
        $error = 'Data formulir tidak valid.';
    } else {
        $name = trim($submittedName);
        $username = trim($submittedUsername);
        $nameLength = function_exists('mb_strlen')
            ? mb_strlen($name, 'UTF-8')
            : strlen($name);

        if ($name === '' || $nameLength > 150) {
            $error = 'Nama wajib diisi dan maksimal 150 karakter.';
        } elseif (!preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $username)) {
            $error = 'Username harus 3–80 karakter: huruf, angka, titik, garis bawah, atau tanda hubung.';
        } elseif (strlen($password) < 12) {
            $error = 'Kata sandi harus memiliki minimal 12 karakter.';
        } elseif ($password !== $passwordConfirmation) {
            $error = 'Konfirmasi kata sandi tidak cocok.';
        } else {
            $lockName = 'si_supervisi_initial_admin';
            $lockStatement = $pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
            $lockStatement->execute(['lock_name' => $lockName]);
            $lockAcquired = (int) $lockStatement->fetchColumn() === 1;

            if (!$lockAcquired) {
                http_response_code(503);
                $error = 'Setup admin sedang diproses atau tidak dapat mengunci proses. Coba lagi.';
            } else {
                try {
                    $currentUserCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
                    if ($currentUserCount > 0) {
                        $setupComplete = true;
                        http_response_code(409);
                    } else {
                        $pdo->beginTransaction();
                        $createAdmin = $pdo->prepare(
                            'INSERT INTO users (name, username, password_hash, role)
                             VALUES (:name, :username, :password_hash, \'admin\')'
                        );
                        $createAdmin->execute([
                            'name' => $name,
                            'username' => $username,
                            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        ]);
                        $adminId = (int) $pdo->lastInsertId();
                        app_write_audit_log(
                            $pdo,
                            [
                                'id' => $adminId,
                                'name' => $name,
                                'username' => $username,
                                'role' => 'admin',
                            ],
                            'account.created',
                            'user',
                            $adminId,
                            'Akun ' . $username . ' dibuat sebagai admin pertama.'
                        );
                        $pdo->commit();
                        $_SESSION['login_success'] = 'Akun admin berhasil dibuat. Silakan masuk dengan akun baru.';
                        header('Location: login.php');
                        exit;
                    }
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log($exception->getMessage());
                    http_response_code(500);
                    $error = 'Akun admin gagal dibuat karena terjadi kesalahan database. Periksa log server.';
                } finally {
                    $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                    $releaseLock->execute(['lock_name' => $lockName]);
                }
            }
        }
    }
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Setup Admin | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="auth-page">
    <main class="auth-card">
        <div class="auth-brand">
            <img src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
        </div>
        <h1>Setup Admin SI-SUPERVISI</h1>

        <?php if ($setupComplete): ?>
            <div class="alert alert-info" role="status">
                Akun admin sudah tersedia. Setup awal telah dikunci.
            </div>
            <a class="btn btn-success w-100" href="login.php">Ke halaman login</a>
        <?php elseif (!$setupTokenConfigured): ?>
            <div class="alert alert-warning" role="alert">
                Token setup belum dikonfigurasi. Salin
                <code>includes/local_config.example.php</code> menjadi
                <code>includes/local_config.php</code>, lalu atur <code>setup_token</code>
                dengan nilai acak minimal 32 karakter. File konfigurasi ini tidak boleh dibagikan.
            </div>
            <a class="btn btn-outline-success w-100" href="login.php">Kembali ke login</a>
        <?php else: ?>
            <p class="auth-subtitle">Buat akun administrator pertama. Setup ini hanya tersedia sebelum ada akun.</p>

            <?php if ($isLocalRequest): ?>
                <div class="alert alert-warning" role="alert">
                    Setup localhost tidak memakai token. Siapa pun yang dapat membuka situs di komputer ini sebelum admin dibuat dapat membuat akun admin.
                    Jangan buka akses jaringan atau internet sebelum setup selesai.
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= $escape($error) ?></div>
            <?php endif; ?>

            <form method="post" action="setup-admin.php">
                <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">

                <?php if ($setupTokenRequired): ?>
                <div class="mb-3">
                    <label class="form-label" for="setup_token">Token setup</label>
                    <input class="form-control" type="password" id="setup_token" name="setup_token" autocomplete="off" required>
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="name">Nama administrator</label>
                    <input class="form-control" id="name" name="name" maxlength="150" value="<?= $escape($name) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="username">Username</label>
                    <input class="form-control" id="username" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9._-]+" value="<?= $escape($username) ?>" autocomplete="username" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">Kata sandi baru</label>
                    <input class="form-control" type="password" id="password" name="password" minlength="12" autocomplete="new-password" required>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password_confirmation">Ulangi kata sandi</label>
                    <input class="form-control" type="password" id="password_confirmation" name="password_confirmation" minlength="12" autocomplete="new-password" required>
                </div>

                <button class="btn btn-success w-100" type="submit">Buat akun admin</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
