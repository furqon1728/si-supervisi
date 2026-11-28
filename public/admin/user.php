<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';

$userId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($userId === false || $userId === null) {
    http_response_code(400);
    exit('ID pengguna tidak valid.');
}

$statement = $pdo->prepare(
    'SELECT id, name, username, role, is_active
     FROM users
     WHERE id = :id
     LIMIT 1'
);
$statement->execute(['id' => $userId]);
$managedUser = $statement->fetch(PDO::FETCH_ASSOC);
if ($managedUser === false) {
    http_response_code(404);
    exit('Pengguna tidak ditemukan.');
}
$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$roleLabels = [
    'admin' => 'Administrator',
    'supervisor' => 'Supervisor',
    'teacher' => 'Guru',
];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola Akun | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p>Administrasi Sistem</p>
            </div>
            <ul class="menu-list">
                <li><a href="dashboard.php"><i class="fas fa-gauge"></i>Dashboard Admin</a></li>
                <li class="active"><a href="users.php"><i class="fas fa-users-gear"></i>Kelola Pengguna</a></li>
                <li><a href="school-settings.php"><i class="fas fa-school"></i>Data Sekolah</a></li>
                <li><a href="../profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <li><a href="../change-password.php"><i class="fas fa-key"></i>Ubah Kata Sandi</a></li>
                <hr>
                <li>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <button type="submit"><i class="fas fa-right-from-bracket"></i>Keluar</button>
                    </form>
                </li>
            </ul>
        </aside>

        <main class="content">
            <div class="topbar">
                <div>
                    <h1 class="h4 mb-0">Kelola Akun</h1>
                    <span class="text-muted">Ubah identitas, role, status, atau password akun.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div>
                        <strong><?= $escape($currentUser['name']) ?></strong>
                        <br><span>Administrator Sistem</span>
                    </div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status">
                    <?= $escape($flash['message']) ?>
                </div>
            <?php endif; ?>

            <div class="row g-4 mt-1">
                <section class="col-lg-6">
                    <div class="panel-card">
                        <h2 class="h5 mb-3">Informasi Akun</h2>
                        <form method="post" action="../../actions/users.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="id" value="<?= (int) $managedUser['id'] ?>">
                            <div class="mb-3">
                                <label class="form-label" for="name">Nama lengkap</label>
                                <input class="form-control" id="name" name="name" maxlength="150" value="<?= $escape($managedUser['name']) ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="username">Username</label>
                                <input class="form-control" id="username" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9._\-]+" value="<?= $escape($managedUser['username']) ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="role">Tipe akun</label>
                                <select class="form-select" id="role" name="role" required>
                                    <?php foreach ($roleLabels as $role => $label): ?>
                                        <option value="<?= $escape($role) ?>" <?= $managedUser['role'] === $role ? 'selected' : '' ?>>
                                            <?= $escape($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="is_active">Status akun</label>
                                <select class="form-select" id="is_active" name="is_active" required>
                                    <option value="1" <?= (int) $managedUser['is_active'] === 1 ? 'selected' : '' ?>>Aktif</option>
                                    <option value="0" <?= (int) $managedUser['is_active'] === 0 ? 'selected' : '' ?>>Nonaktif</option>
                                </select>
                            </div>
                            <?php if ((int) $managedUser['id'] === (int) $currentUser['id']): ?>
                                <p class="form-text">Akun yang sedang digunakan tidak dapat diubah role atau dinonaktifkan.</p>
                            <?php endif; ?>
                            <?php if ($managedUser['role'] === 'teacher'): ?>
                                <p class="form-text">Profil guru diisi oleh pemilik akun. Supervisor dapat menautkan akun ke data guru yang sudah ada.</p>
                            <?php endif; ?>
                            <button class="btn btn-success" type="submit">Simpan Perubahan</button>
                        </form>
                    </div>
                </section>

                <section class="col-lg-6">
                    <div class="panel-card">
                        <h2 class="h5 mb-3">Atur Ulang Password</h2>
                        <p>
                            Akun: <strong><?= $escape($managedUser['username']) ?></strong>
                            (<?= $escape($roleLabels[$managedUser['role']] ?? $managedUser['role']) ?>)
                        </p>
                        <form method="post" action="../../actions/users.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="reset_password">
                            <input type="hidden" name="id" value="<?= (int) $managedUser['id'] ?>">
                            <div class="mb-3">
                                <label class="form-label" for="new_password">Password baru</label>
                                <input class="form-control" type="password" id="new_password" name="password" minlength="12" autocomplete="new-password" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="password_confirmation">Ulangi password baru</label>
                                <input class="form-control" type="password" id="password_confirmation" name="password_confirmation" minlength="12" autocomplete="new-password" required>
                            </div>
                            <button class="btn btn-outline-success" type="submit">Reset Password</button>
                        </form>
                    </div>
                    <a class="btn btn-link mt-3" href="users.php">Kembali ke daftar pengguna</a>
                </section>
            </div>
        </main>
    </div>
</body>
</html>
