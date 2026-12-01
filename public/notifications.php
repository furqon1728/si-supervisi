<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';

$pageSize = 20;
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $requestedPage === false ? 1 : $requestedPage;
$countStatement = $pdo->prepare(
    'SELECT COUNT(*)
     FROM notifications
     WHERE user_id = :user_id'
);
$countStatement->execute(['user_id' => $currentUser['id']]);
$totalNotifications = (int) $countStatement->fetchColumn();
$totalPages = max(1, (int) ceil($totalNotifications / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;
$notificationsStatement = $pdo->prepare(
    'SELECT id, event_type, title, message, target_path, read_at, created_at
     FROM notifications
     WHERE user_id = :user_id
     ORDER BY created_at DESC, id DESC
     LIMIT ' . $pageSize . ' OFFSET ' . $offset
);
$notificationsStatement->execute(['user_id' => $currentUser['id']]);
$notifications = $notificationsStatement->fetchAll(PDO::FETCH_ASSOC);
$unreadCount = app_get_unread_notification_count($pdo, (int) $currentUser['id']);
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$roleLabel = $currentUser['role'] === 'principal'
    ? 'Kepala Sekolah · Supervisor'
    : ($currentUser['role'] === 'supervisor' ? 'Supervisor' : 'Guru');
$isSupervisoryRole = app_user_is_supervisory_role($currentUser);
$appTimezone = new DateTimeZone('Asia/Jakarta');
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Notifikasi | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p><?= $isSupervisoryRole ? 'Sistem Informasi Supervisi Pendidikan' : 'Portal Guru' ?></p>
            </div>
            <ul class="menu-list">
                <?php if ($isSupervisoryRole): ?>
                    <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                    <?php if ($currentUser['role'] === 'supervisor'): ?>
                        <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                    <?php endif; ?>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <?php else: ?>
                    <li><a href="teacher/dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="teacher/supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan Saya</a></li>
                <?php endif; ?>
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <li><a href="change-password.php"><i class="fas fa-key"></i>Ubah Kata Sandi</a></li>
                <hr>
                <li>
                    <form method="post" action="logout.php">
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <button type="submit"><i class="fas fa-right-from-bracket"></i>Keluar</button>
                    </form>
                </li>
            </ul>
        </aside>

        <main class="content">
            <div class="topbar">
                <div>
                    <h1 class="h4 mb-0">Notifikasi</h1>
                    <span class="text-muted"><?= $unreadCount ?> belum dibaca · <?= $totalNotifications ?> notifikasi tersimpan</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $roleLabel ?></span></div>
                </div>
            </div>

            <section class="panel-card mt-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <h2 class="h5 mb-1">Riwayat notifikasi</h2>
                        <p class="text-muted small mb-0">Pemberitahuan tersimpan untuk akun Anda.</p>
                    </div>
                    <?php if ($unreadCount > 0): ?>
                        <form method="post" action="../actions/notifications.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="mark_all_read">
                            <button class="btn btn-outline-success btn-sm" type="submit">Tandai semua dibaca</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if ($notifications === []): ?>
                    <div class="text-center text-muted py-5">
                        <i class="fas fa-bell-slash fa-2x mb-3" aria-hidden="true"></i>
                        <p class="mb-0">Belum ada notifikasi.</p>
                    </div>
                <?php else: ?>
                    <div class="list-group">
                        <?php foreach ($notifications as $notification): ?>
                            <?php $isUnread = $notification['read_at'] === null; ?>
                            <article class="list-group-item <?= $isUnread ? 'bg-body-tertiary border-start border-4 border-success' : '' ?>">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div class="me-auto">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <h3 class="h6 mb-0"><?= $escape($notification['title']) ?></h3>
                                            <?php if ($isUnread): ?><span class="badge text-bg-success">Baru</span><?php endif; ?>
                                        </div>
                                        <p class="mb-1 mt-2"><?= $escape($notification['message']) ?></p>
                                        <small class="text-muted">
                                            <?= $escape((new DateTimeImmutable($notification['created_at'], $appTimezone))->format('d/m/Y H:i')) ?>
                                        </small>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <form method="post" action="../actions/notifications.php">
                                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                            <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
                                            <input type="hidden" name="action" value="open">
                                            <button class="btn btn-sm btn-success" type="submit">
                                                <?= $isUnread ? 'Buka &amp; tandai dibaca' : 'Buka kembali' ?>
                                            </button>
                                        </form>
                                        <?php if ($isUnread): ?>
                                            <form method="post" action="../actions/notifications.php">
                                                <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                                <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
                                                <input type="hidden" name="action" value="mark_read">
                                                <button class="btn btn-sm btn-outline-secondary" type="submit">Tandai dibaca</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($totalPages > 1): ?>
                    <nav class="mt-3" aria-label="Halaman notifikasi">
                        <ul class="pagination pagination-sm justify-content-end mb-0">
                            <li class="page-item <?= $page === 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="notifications.php?page=<?= max(1, $page - 1) ?>" aria-label="Halaman sebelumnya">Sebelumnya</a>
                            </li>
                            <li class="page-item disabled"><span class="page-link">Halaman <?= $page ?> dari <?= $totalPages ?></span></li>
                            <li class="page-item <?= $page === $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="notifications.php?page=<?= min($totalPages, $page + 1) ?>" aria-label="Halaman berikutnya">Berikutnya</a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
