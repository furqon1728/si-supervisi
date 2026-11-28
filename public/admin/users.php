<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);
$oldValues = is_array($flash['old'] ?? null) ? $flash['old'] : [];
$users = $pdo->query(
    'SELECT id, name, username, role, is_active, created_at
     FROM users
     ORDER BY role ASC, name ASC'
)->fetchAll(PDO::FETCH_ASSOC);
$roleLabels = [
    'admin' => 'Administrator',
    'supervisor' => 'Supervisor',
    'teacher' => 'Guru',
];
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola Pengguna | SI-SUPERVISI</title>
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
                    <h1 class="h4 mb-0">Kelola Pengguna</h1>
                    <span class="text-muted">Buat akun dan atur akses ke aplikasi.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div>
                        <strong><?= $escape($currentUser['name']) ?></strong>
                        <br>
                        <span>Administrator Sistem</span>
                    </div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status">
                    <?= $escape($flash['message']) ?>
                </div>
            <?php endif; ?>

            <div class="row g-4 mt-1">
                <section class="col-lg-4">
                    <div class="panel-card">
                        <h2 class="h5 mb-3">Buat Akun</h2>
                        <form method="post" action="../../actions/users.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="create">
                            <div class="mb-3">
                                <label class="form-label" for="name">Nama lengkap</label>
                                <input class="form-control" id="name" name="name" maxlength="150" value="<?= $escape($oldValues['name'] ?? '') ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="username">Username</label>
                                <input class="form-control" id="username" name="username" minlength="3" maxlength="80" pattern="[A-Za-z0-9._\-]+" value="<?= $escape($oldValues['username'] ?? '') ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="role">Tipe akun</label>
                                <select class="form-select" id="role" name="role" required>
                                    <?php foreach ($roleLabels as $role => $label): ?>
                                        <option value="<?= $escape($role) ?>" <?= ($oldValues['role'] ?? 'supervisor') === $role ? 'selected' : '' ?>>
                                            <?= $escape($label) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Supervisor adalah akun untuk petugas supervisi, termasuk pengawas eksternal yang bertugas di sekolah ini. Kepala sekolah diatur terpisah pada Data Sekolah.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="password">Password awal</label>
                                <input class="form-control" type="password" id="password" name="password" minlength="12" autocomplete="new-password" required>
                                <div class="form-text">Minimal 12 karakter. Berikan password awal secara aman.</div>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="password_confirmation">Ulangi password awal</label>
                                <input class="form-control" type="password" id="password_confirmation" name="password_confirmation" minlength="12" autocomplete="new-password" required>
                            </div>
                            <button class="btn btn-success w-100" type="submit">Buat Akun</button>
                        </form>
                        <p class="small text-muted mt-3 mb-0">
                            Guru melengkapi profilnya sendiri saat pertama kali masuk.
                        </p>
                    </div>
                </section>

                <section class="col-lg-8">
                    <div class="panel-card">
                        <h2 class="h5 mb-3">Daftar Akun (<?= count($users) ?>)</h2>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th>Nama</th>
                                        <th>Username</th>
                                        <th>Tipe</th>
                                        <th>Status</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($users as $user): ?>
                                        <tr>
                                            <td><?= $escape($user['name']) ?></td>
                                            <td><?= $escape($user['username']) ?></td>
                                            <td><?= $escape($roleLabels[$user['role']] ?? $user['role']) ?></td>
                                            <td>
                                                <span class="badge <?= (int) $user['is_active'] === 1 ? 'bg-success' : 'bg-secondary' ?>">
                                                    <?= (int) $user['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?>
                                                </span>
                                            </td>
                                            <td>
                                                <a class="btn btn-sm btn-outline-success" href="user.php?id=<?= (int) $user['id'] ?>">
                                                    Kelola
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>
        </main>
    </div>
</body>
</html>
