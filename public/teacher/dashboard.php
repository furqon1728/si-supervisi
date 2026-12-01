<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['teacher']);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/schedules.php';
require_once __DIR__ . '/../../includes/teacher_profile.php';

$teacherProfileStatus = app_require_teacher_profile($pdo, $currentUser);

$teacherStatement = $pdo->prepare(
    'SELECT t.id, t.name, t.subject, u.photo_path
     FROM teachers t
     JOIN users u ON u.id = t.user_id
     WHERE u.id = :user_id
     LIMIT 1'
);
$teacherStatement->execute(['user_id' => $currentUser['id']]);
$teacher = $teacherStatement->fetch(PDO::FETCH_ASSOC);
if ($teacher === false) {
    header('Location: ../profile.php?setup=1');
    exit;
}
$scheduleReminders = app_get_schedule_reminders(
    $pdo,
    $currentUser,
    new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'))
);

$schedules = [];
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'completed' => 0, 'cancelled' => 0];

$countStatement = $pdo->prepare(
    'SELECT status, COUNT(*) AS total
     FROM schedules
     WHERE teacher_id = :teacher_id
     GROUP BY status'
);
$countStatement->execute(['teacher_id' => $teacher['id']]);
foreach ($countStatement->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (array_key_exists($row['status'], $counts)) {
        $counts[$row['status']] = (int) $row['total'];
    }
}
$scheduleTotal = array_sum($counts);
$completionRate = $scheduleTotal > 0
    ? (int) round($counts['completed'] * 100 / $scheduleTotal)
    : 0;
$chartStatuses = [
    ['key' => 'completed', 'label' => 'Selesai', 'color' => '#168255'],
    ['key' => 'approved', 'label' => 'Disetujui', 'color' => '#c29a3d'],
    ['key' => 'pending', 'label' => 'Menunggu tinjauan', 'color' => '#416d9e'],
    ['key' => 'rejected', 'label' => 'Ditolak', 'color' => '#bd5454'],
    ['key' => 'cancelled', 'label' => 'Dibatalkan', 'color' => '#89929c'],
];
$chartStops = [];
$chartOffset = 0.0;
foreach ($chartStatuses as &$chartStatus) {
    $chartStatus['count'] = $counts[$chartStatus['key']];
    $chartStatus['percent'] = $scheduleTotal > 0
        ? round($chartStatus['count'] * 100 / $scheduleTotal)
        : 0;
    $chartEnd = $scheduleTotal > 0
        ? $chartOffset + ($chartStatus['count'] * 100 / $scheduleTotal)
        : 0;
    $chartStops[] = sprintf('%s %.2f%% %.2f%%', $chartStatus['color'], $chartOffset, $chartEnd);
    $chartOffset = $chartEnd;
}
unset($chartStatus);
$statusDonutStyle = $scheduleTotal > 0
    ? 'background: conic-gradient(' . implode(', ', $chartStops) . ');'
    : '';

$documentTaskStatement = $pdo->prepare(
    "SELECT
        COUNT(DISTINCT CASE WHEN d.id IS NULL THEN s.id END) AS missing_lesson_plans,
        COUNT(DISTINCT CASE WHEN d.review_status = 'revision_requested' THEN s.id END) AS revisions_requested,
        COUNT(DISTINCT CASE WHEN d.review_status = 'pending' THEN s.id END) AS lesson_plans_pending
     FROM schedules s
     LEFT JOIN supervision_documents d
       ON d.schedule_id = s.id AND d.category = 'lesson_plan'
     WHERE s.teacher_id = :teacher_id
       AND s.status = 'approved'"
);
$documentTaskStatement->execute(['teacher_id' => $teacher['id']]);
$documentTasks = array_map(
    static function ($value): int {
        return (int) $value;
    },
    $documentTaskStatement->fetch(PDO::FETCH_ASSOC)
);

$scheduleStatement = $pdo->prepare(
    "SELECT s.id, s.scheduled_at, s.status,
            COALESCE(MAX(d.review_status), 'missing') AS lesson_plan_status,
            COUNT(DISTINCT o.stage) AS completed_stages,
            GROUP_CONCAT(DISTINCT o.stage) AS completed_stage_keys
     FROM schedules s
     LEFT JOIN supervision_documents d
       ON d.schedule_id = s.id AND d.category = 'lesson_plan'
     LEFT JOIN observations o ON o.schedule_id = s.id
     WHERE s.teacher_id = :teacher_id
     GROUP BY s.id, s.scheduled_at, s.status
     ORDER BY s.scheduled_at DESC, s.id DESC
     LIMIT 5"
);
$scheduleStatement->execute(['teacher_id' => $teacher['id']]);
$schedules = $scheduleStatement->fetchAll(PDO::FETCH_ASSOC);

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$statusLabels = [
    'pending' => 'Menunggu tinjauan',
    'approved' => 'Disetujui',
    'rejected' => 'Ditolak',
    'completed' => 'Selesai',
    'cancelled' => 'Dibatalkan',
];
$documentStatusLabels = [
    'missing' => 'Belum diunggah',
    'pending' => 'Menunggu telaah',
    'approved' => 'Disetujui',
    'revision_requested' => 'Perlu revisi',
    'not_required' => 'Tidak diperlukan',
];
$observationStages = [
    'pre_observation' => 'Pra-observasi',
    'class_observation' => 'Observasi kelas',
    'follow_up' => 'Tindak lanjut',
];
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Portal Guru | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css?v=calendar-reminders-20261128">
</head>
<body class="dashboard-page">
    <div class="wrapper">
        <aside class="sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-labelledby="appSidebarTitle">
            <div class="logo-section text-center">
                <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2 id="appSidebarTitle">SI-SUPERVISI</h2>
                <p>Portal Guru</p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <li class="active"><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                <li><a href="../profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <li><a href="../schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li><a href="supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                <li><a href="../reports.php"><i class="fas fa-chart-column"></i>Laporan Saya</a></li>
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
                    <h1 class="h4 mb-0">Portal Guru</h1>
                    <span class="text-muted">Lihat dan ajukan jadwal supervisi.</span>
                    </div>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Guru</span></div>
                </div>
            </div>

            <section class="dashboard-hero">
                <div class="dashboard-hero-copy">
                    <span class="dashboard-eyebrow">PORTAL GURU</span>
                    <h2>Selamat datang, <?= $escape($teacher['name']) ?></h2>
                    <p><?= $escape($teacher['subject'] ?: 'Data mata pelajaran belum diisi') ?> · Lihat jadwal dan perkembangan supervisi Anda.</p>
                </div>
                <a class="btn dashboard-hero-button" href="../schedules.php">
                    <i class="fas fa-calendar-plus me-2" aria-hidden="true"></i>Ajukan jadwal
                </a>
                <i class="fas fa-chalkboard-user dashboard-hero-watermark" aria-hidden="true"></i>
            </section>

            <?php if ($scheduleReminders !== []): ?>
                <section class="alert alert-warning mt-3 mb-0" aria-labelledby="teacher-dashboard-reminders-title">
                    <h2 class="h6 mb-2" id="teacher-dashboard-reminders-title">
                        <i class="fas fa-bell me-2" aria-hidden="true"></i>Pengingat jadwal dalam 24 jam
                    </h2>
                    <?php foreach ($scheduleReminders as $reminder): ?>
                        <?php $reminderAt = new DateTimeImmutable($reminder['scheduled_at'], new DateTimeZone('Asia/Jakarta')); ?>
                        <p class="mb-1">
                            <?= $escape($reminderAt->format('d/m/Y H:i')) ?>
                            · Kelas <?= $escape($reminder['class_name'] ?? '-') ?>
                            · <?= (int) $reminder['duration_minutes'] ?> menit
                        </p>
                    <?php endforeach; ?>
                    <a class="small" href="../schedules.php#schedule-calendar-title">Buka kalender jadwal</a>
                    <p class="small mb-0 mt-1">Pengingat tampil saat Anda membuka aplikasi; belum dikirim melalui email atau WhatsApp.</p>
                </section>
            <?php endif; ?>

            <div class="row g-3 g-xl-4 dashboard-stat-grid">
                <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-gold"><span class="dashboard-stat-icon"><i class="fas fa-hourglass-half" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Menunggu tinjauan</p><h2><?= $counts['pending'] ?></h2></div></div></div>
                <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-blue"><span class="dashboard-stat-icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Disetujui</p><h2><?= $counts['approved'] ?></h2></div></div></div>
                <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-navy"><span class="dashboard-stat-icon"><i class="fas fa-circle-check" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Selesai</p><h2><?= $counts['completed'] ?></h2></div></div></div>
                <div class="col-12 col-sm-6 col-xl-3"><div class="info-card dashboard-stat-card stat-slate"><span class="dashboard-stat-icon"><i class="fas fa-ban" aria-hidden="true"></i></span><div><p class="dashboard-stat-label">Ditolak</p><h2><?= $counts['rejected'] ?></h2></div></div></div>
            </div>

            <div class="row g-3 g-xl-4 mt-1">
                <div class="col-xl-7">
                    <section class="dashboard-panel h-100">
                        <div class="dashboard-panel-heading">
                            <div>
                                <h2 class="h5 mb-1">Status jadwal Anda</h2>
                                <p class="text-muted small mb-0">Perkembangan pengajuan supervisi</p>
                            </div>
                            <span class="dashboard-period-badge">Total <?= $scheduleTotal ?></span>
                        </div>
                        <div class="dashboard-chart-layout">
                            <div class="status-donut" style="<?= $escape($statusDonutStyle) ?>" role="img" aria-label="Status jadwal: <?= $counts['completed'] ?> selesai dari <?= $scheduleTotal ?>">
                                <div class="status-donut-center"><strong><?= $completionRate ?>%</strong><span>selesai</span></div>
                            </div>
                            <div class="status-legend">
                                <?php foreach ($chartStatuses as $chartStatus): ?>
                                    <div class="status-legend-row">
                                        <span class="status-legend-label"><span class="status-legend-dot" style="--legend-color:<?= $escape($chartStatus['color']) ?>"></span><?= $escape($chartStatus['label']) ?></span>
                                        <strong><?= $chartStatus['count'] ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </section>
                </div>
                <div class="col-xl-5">
                    <section class="dashboard-panel dashboard-action-panel h-100">
                        <span class="dashboard-action-icon"><i class="fas fa-list-check" aria-hidden="true"></i></span>
                        <h2 class="h5">Tugas berikutnya</h2>
                        <p class="text-muted">Hal yang perlu Anda lakukan atau pantau.</p>
                        <div class="list-group list-group-flush">
                            <?php if ($documentTasks['revisions_requested'] > 0): ?>
                                <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="supervision-documents.php">
                                    Revisi RPP
                                    <span class="badge text-bg-danger rounded-pill"><?= $documentTasks['revisions_requested'] ?></span>
                                </a>
                            <?php endif; ?>
                            <?php if ($documentTasks['missing_lesson_plans'] > 0): ?>
                                <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="supervision-documents.php">
                                    Unggah RPP
                                    <span class="badge text-bg-warning rounded-pill"><?= $documentTasks['missing_lesson_plans'] ?></span>
                                </a>
                            <?php endif; ?>
                            <?php if ($counts['completed'] > 0): ?>
                                <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="../reports.php">
                                    Laporan siap dilihat
                                    <span class="badge text-bg-success rounded-pill"><?= $counts['completed'] ?></span>
                                </a>
                            <?php endif; ?>
                            <?php if ($documentTasks['lesson_plans_pending'] > 0): ?>
                                <div class="list-group-item d-flex justify-content-between gap-3 px-0 text-muted">
                                    RPP menunggu telaah
                                    <span class="badge text-bg-secondary rounded-pill"><?= $documentTasks['lesson_plans_pending'] ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ($counts['pending'] > 0): ?>
                                <div class="list-group-item d-flex justify-content-between gap-3 px-0 text-muted">
                                    Jadwal menunggu persetujuan
                                    <span class="badge text-bg-secondary rounded-pill"><?= $counts['pending'] ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ($counts['rejected'] > 0): ?>
                                <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="../schedules.php">
                                    Periksa jadwal yang ditolak
                                    <span class="badge text-bg-danger rounded-pill"><?= $counts['rejected'] ?></span>
                                </a>
                            <?php endif; ?>
                            <?php if ($counts['approved'] > 0): ?>
                                <div class="list-group-item d-flex justify-content-between gap-3 px-0 text-muted">
                                    Supervisi sedang berjalan
                                    <span class="badge text-bg-primary rounded-pill"><?= $counts['approved'] ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if (
                                $documentTasks['revisions_requested'] === 0
                                && $documentTasks['missing_lesson_plans'] === 0
                                && $counts['completed'] === 0
                                && $documentTasks['lesson_plans_pending'] === 0
                                && $counts['pending'] === 0
                                && $counts['rejected'] === 0
                                && $counts['approved'] === 0
                            ): ?>
                                <p class="small text-muted mb-0">Belum ada tindakan yang perlu dilakukan. Anda dapat mengajukan jadwal baru.</p>
                                <a class="btn btn-primary mt-3" href="../schedules.php">Ajukan jadwal supervisi</a>
                            <?php endif; ?>
                        </div>
                    </section>
                </div>
            </div>

            <section class="dashboard-panel dashboard-recent-panel mt-3 mt-xl-4">
                <div class="dashboard-panel-heading">
                    <div>
                        <h2 class="h5 mb-1">Progres supervisi Anda</h2>
                        <p class="text-muted small mb-0">Checklist RPP dan tiga tahap observasi untuk lima jadwal terakhir</p>
                    </div>
                    <a class="btn btn-outline-primary btn-sm" href="../schedules.php">Lihat semua</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle dashboard-table mb-0">
                        <thead><tr><th>Waktu</th><th>Checklist progres</th><th>Status</th><th>Tindak lanjut</th></tr></thead>
                        <tbody>
                            <?php if ($schedules === []): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">Belum ada jadwal supervisi.</td></tr>
                            <?php else: ?>
                                <?php foreach ($schedules as $schedule): ?>
                                    <?php
                                    $lessonPlanStatus = (string) $schedule['lesson_plan_status'];
                                    $completedStages = (int) $schedule['completed_stages'];
                                    $completedStageKeys = array_fill_keys(
                                        explode(',', (string) $schedule['completed_stage_keys']),
                                        true
                                    );
                                    $progressSteps = ($lessonPlanStatus === 'approved' ? 1 : 0) + $completedStages;
                                    $progressPercentage = (int) round($progressSteps * 100 / 4);
                                    if ($schedule['status'] === 'completed') {
                                        $nextAction = 'Lihat laporan';
                                        $nextActionUrl = '../reports.php';
                                    } elseif ($schedule['status'] === 'pending') {
                                        $nextAction = 'Menunggu persetujuan';
                                        $nextActionUrl = '';
                                    } elseif ($schedule['status'] === 'rejected') {
                                        $nextAction = 'Periksa pengajuan';
                                        $nextActionUrl = '../schedules.php';
                                    } elseif ($schedule['status'] === 'cancelled') {
                                        $nextAction = 'Jadwal dibatalkan';
                                        $nextActionUrl = '';
                                    } elseif ($lessonPlanStatus === 'revision_requested') {
                                        $nextAction = 'Unggah revisi RPP';
                                        $nextActionUrl = 'supervision-documents.php?schedule_id=' . (int) $schedule['id'];
                                    } elseif ($lessonPlanStatus === 'missing') {
                                        $nextAction = 'Unggah RPP';
                                        $nextActionUrl = 'supervision-documents.php?schedule_id=' . (int) $schedule['id'];
                                    } elseif ($lessonPlanStatus === 'pending') {
                                        $nextAction = 'RPP menunggu telaah';
                                        $nextActionUrl = 'supervision-documents.php?schedule_id=' . (int) $schedule['id'];
                                    } else {
                                        $nextAction = 'Menunggu observasi supervisor';
                                        $nextActionUrl = '';
                                    }
                                    ?>
                                    <tr>
                                        <td><?= $escape($schedule['scheduled_at']) ?></td>
                                        <td>
                                            <div class="small mb-2">
                                                RPP: <?= $escape($documentStatusLabels[$lessonPlanStatus] ?? $lessonPlanStatus) ?>
                                                · Observasi: <?= $completedStages ?>/3 tahap
                                            </div>
                                            <div class="d-flex flex-wrap gap-1 mb-2">
                                                <?php foreach ($observationStages as $stageKey => $stageLabel): ?>
                                                    <span class="badge <?= isset($completedStageKeys[$stageKey]) ? 'text-bg-success' : 'text-bg-light' ?>">
                                                        <?= isset($completedStageKeys[$stageKey]) ? '✓ ' : '' ?><?= $escape($stageLabel) ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="progress" role="progressbar" aria-label="Progres supervisi" aria-valuenow="<?= $progressPercentage ?>" aria-valuemin="0" aria-valuemax="100">
                                                <div class="progress-bar" style="width:<?= $progressPercentage ?>%"></div>
                                            </div>
                                        </td>
                                        <td><span class="badge rounded-pill <?= $schedule['status'] === 'completed' ? 'text-bg-success' : ($schedule['status'] === 'rejected' ? 'text-bg-danger' : ($schedule['status'] === 'approved' ? 'text-bg-primary' : 'text-bg-secondary')) ?>"><?= $escape($statusLabels[$schedule['status']] ?? $schedule['status']) ?></span></td>
                                        <td>
                                            <?php if ($nextActionUrl !== ''): ?>
                                                <a href="<?= $escape($nextActionUrl) ?>"><?= $escape($nextAction) ?></a>
                                            <?php else: ?>
                                                <span class="text-muted"><?= $escape($nextAction) ?></span>
                                            <?php endif; ?>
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
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
</body>
</html>
