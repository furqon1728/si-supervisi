<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';

$summary = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        SUM(is_active = 1) AS active,
        SUM(role = 'admin' AND is_active = 1) AS admins,
        SUM(role = 'principal' AND is_active = 1) AS principals,
        SUM(role = 'supervisor' AND is_active = 1) AS supervisors,
        SUM(role = 'teacher' AND is_active = 1) AS teachers
     FROM users"
)->fetch(PDO::FETCH_ASSOC);
$recentUsers = $pdo->query(
    'SELECT name, username, role, is_active, created_at
     FROM users
     ORDER BY created_at DESC, id DESC
     LIMIT 5'
)->fetchAll(PDO::FETCH_ASSOC);
$roleLabels = [
    'admin' => 'Administrator',
    'principal' => 'Kepala Sekolah',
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
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Sistem | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="dashboard-page">
    <div class="wrapper">
        <aside class="sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-labelledby="appSidebarTitle">
            <div class="logo-section text-center">
                <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2 id="appSidebarTitle">SI-SUPERVISI</h2>
                <p>Administrasi Sistem</p>
            </div>
            <ul class="menu-list">
                <li class="active"><a href="dashboard.php"><i class="fas fa-gauge"></i>Dashboard Admin</a></li>
                <li><a href="users.php"><i class="fas fa-users-gear"></i>Kelola Pengguna</a></li>
                <li><a href="school-settings.php"><i class="fas fa-school"></i>Data Sekolah</a></li>
                <li><a href="activity-log.php"><i class="fas fa-clock-rotate-left"></i>Riwayat Aktivitas</a></li>
                <li><a href="backup.php"><i class="fas fa-database"></i>Backup Data</a></li>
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

        <main class="content dashboard-content">
            <div class="topbar dashboard-topbar">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn btn-light dashboard-menu-toggle d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar" aria-label="Buka menu navigasi">
                        <i class="fas fa-bars" aria-hidden="true"></i>
                    </button>
                    <div>
                    <h1 class="h4 mb-0">Dashboard Administrator</h1>
                    <span class="text-muted">Pengelolaan akun dan akses aplikasi.</span>
                    </div>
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

            <section class="dashboard-hero">
                <div class="dashboard-hero-copy">
                    <span class="dashboard-eyebrow">ADMINISTRASI SISTEM</span>
                    <h2>Kelola akses dengan mudah</h2>
                    <p>Atur akun pengguna dan hak akses. Kegiatan supervisi dikelola melalui akun supervisor.</p>
                </div>
                <a class="btn dashboard-hero-button" href="users.php">
                    <i class="fas fa-users-gear me-2" aria-hidden="true"></i>Kelola pengguna
                </a>
                <i class="fas fa-shield-halved dashboard-hero-watermark" aria-hidden="true"></i>
            </section>

            <div class="row g-3 g-xl-4 dashboard-stat-grid">
                <div class="col-12 col-sm-6 col-xl-4">
                    <div class="info-card dashboard-stat-card stat-navy">
                        <span class="dashboard-stat-icon"><i class="fas fa-users" aria-hidden="true"></i></span>
                        <div>
                            <p class="dashboard-stat-label">Total akun</p>
                            <h2><?= (int) $summary['total'] ?></h2>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-xl-4">
                    <div class="info-card dashboard-stat-card stat-blue">
                        <span class="dashboard-stat-icon"><i class="fas fa-user-check" aria-hidden="true"></i></span>
                        <div>
                            <p class="dashboard-stat-label">Akun aktif</p>
                            <h2><?= (int) $summary['active'] ?></h2>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-6 col-xl-4">
                    <div class="info-card dashboard-stat-card stat-gold">
                        <span class="dashboard-stat-icon"><i class="fas fa-user-slash" aria-hidden="true"></i></span>
                        <div>
                            <p class="dashboard-stat-label">Akun nonaktif</p>
                            <h2><?= (int) $summary['total'] - (int) $summary['active'] ?></h2>
                        </div>
                    </div>
                </div>
            </div>

            <section class="dashboard-panel dashboard-recent-panel mt-3 mt-xl-4">
                <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <h2 class="h5 mb-1">Ringkasan Pengguna</h2>
                        <p class="text-muted mb-0">
                                Administrator aktif: <?= (int) $summary['admins'] ?> ·
                                Kepala Sekolah aktif: <?= (int) $summary['principals'] ?> ·
                                Supervisor aktif: <?= (int) $summary['supervisors'] ?> ·
                                Akun guru aktif: <?= (int) $summary['teachers'] ?>
                        </p>
                    </div>
                    <a class="btn btn-success" href="users.php">Kelola Pengguna</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle dashboard-table mb-0">
                        <thead>
                            <tr>
                                <th>Nama</th>
                                <th>Username</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Dibuat</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentUsers as $user): ?>
                                <tr>
                                    <td><?= $escape($user['name']) ?></td>
                                    <td><?= $escape($user['username']) ?></td>
                                    <td><?= $escape($roleLabels[$user['role']] ?? $user['role']) ?></td>
                                    <td>
                                        <span class="badge <?= (int) $user['is_active'] === 1 ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= (int) $user['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?>
                                        </span>
                                    </td>
                                    <td><?= $escape($user['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
</body>
</html>
