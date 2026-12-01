<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/teacher_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

$isSupervisor = app_user_is_supervisory_role($currentUser);
if (!$isSupervisor) {
    app_require_teacher_profile($pdo, $currentUser);
}
$teacherId = null;
if ($isSupervisor) {
    $reportsStatement = $pdo->prepare(
        "SELECT s.id, s.scheduled_at, t.name AS teacher_name, t.subject,
                (SELECT COUNT(*) FROM observations o WHERE o.schedule_id = s.id) AS stage_count
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.status = 'completed'
           AND " . app_supervisor_teacher_scope_sql('t', 'reports_supervisor_id') . "
         ORDER BY s.scheduled_at DESC, s.id DESC"
    );
    $reportsStatement->execute(['reports_supervisor_id' => (int) $currentUser['id']]);
    $reports = $reportsStatement->fetchAll(PDO::FETCH_ASSOC);
} else {
    $teacherStatement = $pdo->prepare(
        'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
    );
    $teacherStatement->execute(['user_id' => $currentUser['id']]);
    $teacherId = $teacherStatement->fetchColumn();
    if ($teacherId === false) {
        header('Location: profile.php?setup=1');
        exit;
    }

    $reportsStatement = $pdo->prepare(
        "SELECT s.id, s.scheduled_at, t.name AS teacher_name, t.subject,
                (SELECT COUNT(*) FROM observations o WHERE o.schedule_id = s.id) AS stage_count
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.status = 'completed' AND t.id = :teacher_id
         ORDER BY s.scheduled_at DESC, s.id DESC"
    );
    $reportsStatement->execute(['teacher_id' => $teacherId]);
    $reports = $reportsStatement->fetchAll(PDO::FETCH_ASSOC);
}
$pageTitle = $isSupervisor ? 'Laporan Supervisi' : 'Laporan Supervisi Saya';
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
    <title><?= $escape($pageTitle) ?> | SI-SUPERVISI</title>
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
                <p><?= $isSupervisor ? 'Sistem Informasi<br>Supervisi Pendidikan' : 'Portal Guru' ?></p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <?php if ($isSupervisor): ?>
                    <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                    <?php if ($currentUser['role'] === 'supervisor'): ?>
                        <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                    <?php endif; ?>
                <?php else: ?>
                    <li><a href="teacher/dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="teacher/supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                <?php endif; ?>
                <li class="active"><a href="reports.php"><i class="fas fa-chart-column"></i><?= $isSupervisor ? 'Laporan' : 'Laporan Saya' ?></a></li>
                <?php if ($isSupervisor): ?>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <?php endif; ?>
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
                    <h1 class="h4 mb-0"><?= $escape($pageTitle) ?></h1>
                    <span class="text-muted"><?= $isSupervisor ? 'Lihat dan cetak hasil supervisi yang sudah selesai.' : 'Lihat hasil supervisi yang sudah selesai untuk akunmu.' ?></span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $currentUser['role'] === 'principal' ? 'Kepala Sekolah · Supervisor' : ($isSupervisor ? 'Supervisor' : 'Guru') ?></span></div>
                </div>
            </div>

            <section class="panel-card mt-4">
                <h2 class="h5 mb-3">Laporan Tersedia (<?= count($reports) ?>)</h2>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Waktu Jadwal</th>
                                <th>Guru</th>
                                <th>Mata Pelajaran</th>
                                <th>Tahap Tersimpan</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($reports === []): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">
                                        <?php if ($isSupervisor): ?>
                                            Belum ada laporan. Laporan tersedia setelah semua tahap observasi disimpan.
                                            <a href="observations.php">Lihat observasi</a>.
                                        <?php else: ?>
                                            Belum ada laporan supervisi yang selesai untuk akunmu.
                                            <a href="schedules.php">Lihat jadwal supervisi</a>.
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($reports as $report): ?>
                                    <tr>
                                        <td><?= $escape($report['scheduled_at']) ?></td>
                                        <td><?= $escape($report['teacher_name']) ?></td>
                                        <td><?= $escape($report['subject'] ?? '-') ?></td>
                                        <td><?= (int) $report['stage_count'] ?> dari 3</td>
                                        <td>
                                            <a class="btn btn-sm btn-outline-success" href="report.php?schedule_id=<?= (int) $report['id'] ?>">
                                                <i class="fas fa-file-lines me-1" aria-hidden="true"></i>Lihat Laporan
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>
</body>
</html>
