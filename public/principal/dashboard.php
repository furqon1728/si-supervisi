<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['principal']);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/notifications.php';

$summary = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM teachers) AS teachers,
        (SELECT COUNT(DISTINCT sta.teacher_id)
         FROM supervisor_teacher_assignments sta
         JOIN users su ON su.id = sta.supervisor_user_id
         WHERE sta.is_active = 1
           AND sta.starts_on <= CURRENT_DATE()
           AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
           AND su.role IN ('supervisor', 'principal')
           AND su.is_active = 1) AS assigned_teachers,
        (SELECT COUNT(*) FROM users
         WHERE role IN ('supervisor', 'principal') AND is_active = 1) AS active_supervisors"
)->fetch(PDO::FETCH_ASSOC);
$summary['unassigned_teachers'] = max(
    0,
    (int) $summary['teachers'] - (int) $summary['assigned_teachers']
);
$scheduleSummary = $pdo->query(
    "SELECT
        SUM(status = 'pending') AS pending,
        SUM(status = 'approved') AS approved,
        SUM(status = 'completed') AS completed
     FROM schedules"
)->fetch(PDO::FETCH_ASSOC);
$supervisors = $pdo->query(
    "SELECT u.id, u.name, u.username, u.role, COUNT(DISTINCT sta.teacher_id) AS teacher_count
     FROM users u
     LEFT JOIN supervisor_teacher_assignments sta
       ON sta.supervisor_user_id = u.id
      AND sta.is_active = 1
      AND sta.starts_on <= CURRENT_DATE()
      AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
     WHERE u.role IN ('supervisor', 'principal') AND u.is_active = 1
     GROUP BY u.id, u.name, u.username, u.role
     ORDER BY u.name"
)->fetchAll(PDO::FETCH_ASSOC);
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
    <title>Ringkasan Sekolah | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="dashboard-page">
<div class="wrapper">
    <aside class="sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-labelledby="appSidebarTitle">
        <div class="logo-section text-center">
            <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
            <h2 id="appSidebarTitle">SI-SUPERVISI</h2><p>Portal Kepala Sekolah</p>
        </div>
        <ul class="menu-list">
            <li class="active"><a href="dashboard.php"><i class="fas fa-gauge"></i>Ringkasan</a></li>
            <li><a href="assignments.php"><i class="fas fa-people-arrows-left-right"></i>Penugasan Supervisor</a></li>
            <li><a href="../dashboard.php"><i class="fas fa-clipboard-check"></i>Supervisi Saya</a></li>
            <?= app_notification_navigation_item($pdo, $currentUser) ?>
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
                    <h1 class="h5 mb-1">Ringkasan Sekolah</h1>
                    <span class="text-muted small">Penugasan Guru dan aktivitas supervisi sekolah</span>
                </div>
            </div>
            <div class="user-info">
                <?= app_user_avatar($currentUser) ?>
                <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Kepala Sekolah</span></div>
            </div>
        </div>
        <section class="dashboard-hero">
            <div class="dashboard-hero-copy">
                <span class="dashboard-eyebrow">PENGELOLAAN SEKOLAH</span>
                <h2>Selamat datang, <?= $escape($currentUser['name']) ?></h2>
                <p>Tetapkan penanggung jawab Guru dan pantau ringkasan aktivitas supervisi sekolah.</p>
            </div>
            <a class="btn dashboard-hero-button" href="assignments.php">
                <i class="fas fa-people-arrows-left-right me-2" aria-hidden="true"></i>Kelola penugasan
            </a>
            <i class="fas fa-school dashboard-hero-watermark" aria-hidden="true"></i>
        </section>
        <section class="alert alert-info mt-3 mb-0">
            Ringkasan ini mencakup data sekolah. Untuk melakukan supervisi, Kepala Sekolah hanya dapat mengakses Guru yang ditugaskan langsung kepadanya.
        </section>
        <?php if ($summary['unassigned_teachers'] > 0): ?>
            <section class="alert alert-warning mt-3 mb-0">
                <?= (int) $summary['unassigned_teachers'] ?> profil Guru belum memiliki penanggung jawab aktif dan belum dapat digunakan pada proses supervisi.
                <a href="assignments.php" class="alert-link">Tetapkan penanggung jawab</a>.
            </section>
        <?php endif; ?>
        <section class="row g-3 g-xl-4 dashboard-stat-grid mt-1" aria-label="Ringkasan data Guru">
            <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-navy"><span class="dashboard-stat-icon"><i class="fas fa-users" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Guru terdaftar</p><h2><?= (int) $summary['teachers'] ?></h2></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-blue"><span class="dashboard-stat-icon"><i class="fas fa-people-arrows-left-right" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Dengan penugasan aktif</p><h2><?= (int) $summary['assigned_teachers'] ?></h2></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-gold"><span class="dashboard-stat-icon"><i class="fas fa-user-clock" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Belum ditugaskan</p><h2><?= (int) $summary['unassigned_teachers'] ?></h2></div></div></div>
            <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-slate"><span class="dashboard-stat-icon"><i class="fas fa-user-shield" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Akun penanggung jawab aktif</p><h2><?= (int) $summary['active_supervisors'] ?></h2></div></div></div>
        </section>
        <section class="row g-3 g-xl-4 dashboard-stat-grid" aria-label="Aktivitas supervisi sekolah">
            <div class="col-12 col-sm-6 col-xl-4"><div class="info-card dashboard-stat-card stat-gold"><span class="dashboard-stat-icon"><i class="fas fa-hourglass-half" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Jadwal menunggu tinjauan</p><h2><?= (int) ($scheduleSummary['pending'] ?? 0) ?></h2></div></div></div>
            <div class="col-12 col-sm-6 col-xl-4"><div class="info-card dashboard-stat-card stat-blue"><span class="dashboard-stat-icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Jadwal disetujui</p><h2><?= (int) ($scheduleSummary['approved'] ?? 0) ?></h2></div></div></div>
            <div class="col-12 col-sm-6 col-xl-4"><div class="info-card dashboard-stat-card stat-navy"><span class="dashboard-stat-icon"><i class="fas fa-circle-check" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Supervisi selesai</p><h2><?= (int) ($scheduleSummary['completed'] ?? 0) ?></h2></div></div></div>
        </section>
        <section class="dashboard-panel dashboard-recent-panel mt-1">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 class="h5 mb-1">Ringkasan penugasan</h2>
                    <p class="text-muted small mb-0">Jumlah Guru dengan penugasan yang berlaku saat ini</p>
                </div>
                <a class="btn btn-outline-primary btn-sm" href="assignments.php">Kelola penugasan</a>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle dashboard-table mb-0">
                    <thead><tr><th>Penanggung jawab</th><th>Username</th><th>Peran</th><th>Guru aktif</th></tr></thead>
                    <tbody>
                    <?php foreach ($supervisors as $supervisor): ?>
                        <tr><td><?= $escape($supervisor['name']) ?></td><td><?= $escape($supervisor['username']) ?></td><td><?= $supervisor['role'] === 'principal' ? 'Kepala Sekolah' : 'Supervisor' ?></td><td><?= (int) $supervisor['teacher_count'] ?></td></tr>
                    <?php endforeach; ?>
                    <?php if ($supervisors === []): ?>
                        <tr><td colspan="4" class="text-center text-muted">Belum ada akun yang dapat ditugaskan.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
</body>
</html>
