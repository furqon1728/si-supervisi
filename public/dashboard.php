<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/schedules.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';
$displayName = htmlspecialchars($currentUser['name'], ENT_QUOTES, 'UTF-8');
$scheduleReminders = app_get_schedule_reminders(
    $pdo,
    $currentUser,
    new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'))
);
$teacherCountStatement = $pdo->prepare(
    'SELECT COUNT(*)
     FROM teachers t
     WHERE ' . app_supervisor_teacher_scope_sql('t', 'dashboard_teacher_id')
);
$teacherCountStatement->execute(['dashboard_teacher_id' => (int) $currentUser['id']]);
$teacherCount = (int) $teacherCountStatement->fetchColumn();
$scheduleSummaryStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(status = 'completed') AS completed,
        SUM(status = 'pending') AS pending,
        SUM(status = 'approved') AS approved,
        SUM(status = 'rejected') AS rejected,
        SUM(status = 'cancelled') AS cancelled
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     WHERE " . app_supervisor_teacher_scope_sql('t', 'dashboard_summary_id')
);
$scheduleSummaryStatement->execute(['dashboard_summary_id' => (int) $currentUser['id']]);
$scheduleSummary = $scheduleSummaryStatement->fetch(PDO::FETCH_ASSOC);
$scheduleSummary = array_map(
    static function ($value): int {
        return (int) ($value ?? 0);
    },
    $scheduleSummary
);
$scheduleSummary['unfinished'] = $scheduleSummary['pending'] + $scheduleSummary['approved'];
$completionRate = $scheduleSummary['total'] > 0
    ? (int) round($scheduleSummary['completed'] * 100 / $scheduleSummary['total'])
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
    $chartStatus['count'] = $scheduleSummary[$chartStatus['key']];
    $chartStatus['percent'] = $scheduleSummary['total'] > 0
        ? round($chartStatus['count'] * 100 / $scheduleSummary['total'])
        : 0;
    $chartEnd = $scheduleSummary['total'] > 0
        ? $chartOffset + ($chartStatus['count'] * 100 / $scheduleSummary['total'])
        : 0;
    $chartStops[] = sprintf(
        '%s %.2f%% %.2f%%',
        $chartStatus['color'],
        $chartOffset,
        $chartEnd
    );
    $chartOffset = $chartEnd;
}
unset($chartStatus);
$statusDonutStyle = $scheduleSummary['total'] > 0
    ? 'background: conic-gradient(' . implode(', ', $chartStops) . ');'
    : '';
$dashboardTasksStatement = $pdo->prepare(
    "SELECT
        (SELECT COUNT(*)
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.status = 'pending'
           AND " . app_supervisor_teacher_scope_sql('t', 'dashboard_pending_id') . ") AS pending_schedules,
        (SELECT COUNT(DISTINCT d.schedule_id)
         FROM supervision_documents d
         JOIN schedules s ON s.id = d.schedule_id
         JOIN teachers t ON t.id = s.teacher_id
         WHERE d.category = 'lesson_plan'
           AND d.review_status = 'pending'
           AND s.status IN ('approved', 'completed')
           AND " . app_supervisor_teacher_scope_sql('t', 'dashboard_documents_id') . ") AS pending_lesson_plans,
        (SELECT COUNT(*)
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.status = 'approved'
           AND " . app_supervisor_teacher_scope_sql('t', 'dashboard_observations_id') . "
           AND EXISTS (
               SELECT 1
               FROM supervision_documents d
               WHERE d.schedule_id = s.id
                 AND d.category = 'lesson_plan'
                 AND d.review_status = 'approved'
           )
           AND (SELECT COUNT(*) FROM observations o WHERE o.schedule_id = s.id) < 3
        ) AS incomplete_observations,
        (SELECT COUNT(*)
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.status = 'completed'
           AND " . app_supervisor_teacher_scope_sql('t', 'dashboard_reports_id') . ") AS reports_ready"
);
$dashboardTasksStatement->execute([
    'dashboard_pending_id' => (int) $currentUser['id'],
    'dashboard_documents_id' => (int) $currentUser['id'],
    'dashboard_observations_id' => (int) $currentUser['id'],
    'dashboard_reports_id' => (int) $currentUser['id'],
]);
$dashboardTasks = array_map(
    static function ($value): int {
        return (int) $value;
    },
    $dashboardTasksStatement->fetch(PDO::FETCH_ASSOC)
);
$progressStatement = $pdo->prepare(
    "    SELECT s.id, s.scheduled_at, s.status, t.name AS teacher_name,
            COALESCE(MAX(d.review_status), 'missing') AS lesson_plan_status,
           COUNT(DISTINCT o.stage) AS completed_stages,
           GROUP_CONCAT(DISTINCT o.stage) AS completed_stage_keys
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     LEFT JOIN supervision_documents d
       ON d.schedule_id = s.id AND d.category = 'lesson_plan'
     LEFT JOIN observations o ON o.schedule_id = s.id
     WHERE s.status IN ('approved', 'completed')
       AND " . app_supervisor_teacher_scope_sql('t', 'dashboard_progress_id') . "
     GROUP BY s.id, s.scheduled_at, s.status, t.name
     ORDER BY s.scheduled_at DESC, s.id DESC
     LIMIT 5"
);
$progressStatement->execute(['dashboard_progress_id' => (int) $currentUser['id']]);
$supervisionProgress = $progressStatement->fetchAll(PDO::FETCH_ASSOC);
$scheduleStatusLabels = [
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
$roleLabels = [
    'admin' => 'Administrator',
    'supervisor' => 'Supervisor',
    'principal' => 'Kepala Sekolah · Supervisor',
    'teacher' => 'Guru',
];
$roleLabel = $roleLabels[$currentUser['role']] ?? 'Pengguna';
?>
<!doctype html>
<html lang="id">
  <head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SI-SUPERVISI | Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer" />
    
    <link rel="stylesheet" href="assets/css/style.css?v=calendar-reminders-20261128">
  </head>
  <body class="dashboard-page">
    <div class="wrapper">

    <!-- SIDEBAR -->
    <aside class="sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-labelledby="appSidebarTitle">

        <div class="logo-section text-center">

            <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">

            <h2 id="appSidebarTitle">SI-SUPERVISI</h2>

            <p>Sistem Informasi<br>Supervisi Pendidikan</p>

        </div>

        <ul class="menu-list">
            <?= app_notification_navigation_item($pdo, $currentUser) ?>
            <?= app_principal_navigation_items($currentUser) ?>

            <li class="active">
                <a href="dashboard.php">
                    <i class="fas fa-home"></i>
                    Dashboard
                </a>
            </li>

            <li>
                <a href="guru.php">
                    <i class="fas fa-users"></i>
                    Data Guru
                </a>
            </li>

            <li>
                <a href="schedules.php">
                    <i class="fas fa-calendar-check"></i>
                    Jadwal Supervisi
                </a>
            </li>

            <li>
                <a href="observations.php">
                    <i class="fas fa-clipboard-check"></i>
                    Observasi & Penilaian
                </a>
            </li>

            <?php if ($currentUser['role'] === 'supervisor'): ?>
                <li>
                    <a href="indicators.php">
                        <i class="fas fa-list-check"></i>
                        Indikator Penilaian
                    </a>
                </li>
            <?php endif; ?>

            <li>
                <a href="reports.php">
                    <i class="fas fa-chart-column"></i>
                    Laporan
                </a>
            </li>

            <li>
                <a href="profile.php">
                    <i class="fas fa-id-card"></i>
                    Profil Saya
                </a>
            </li>

            <li>
                <a href="change-password.php">
                    <i class="fas fa-key"></i>
                    Ubah Kata Sandi
                </a>
            </li>

            <hr>

            <li>
                <form method="post" action="logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars(app_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
                    >
                    <button type="submit">
                    <i class="fas fa-right-from-bracket"></i>
                    Keluar
                    </button>
                </form>
            </li>

        </ul>

    </aside>

    <!-- CONTENT -->
    <main class="content dashboard-content">

        <!-- TOPBAR -->
        <div class="topbar dashboard-topbar">
            <div class="d-flex align-items-center gap-3">
                <button
                    class="btn btn-light dashboard-menu-toggle d-lg-none"
                    type="button"
                    data-bs-toggle="offcanvas"
                    data-bs-target="#appSidebar"
                    aria-controls="appSidebar"
                    aria-label="Buka menu navigasi"
                >
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <h1 class="h5 mb-1">Dashboard</h1>
                    <span class="text-muted small">Ringkasan kegiatan supervisi pembelajaran</span>
                </div>
            </div>

            <div class="user-info">

                <?= app_user_avatar($currentUser) ?>

                <div>
                    <strong><?= $displayName ?></strong>
                    <br>
                    <?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?>
                </div>

            </div>

        </div>

        <section class="dashboard-hero">
            <div class="dashboard-hero-copy">
                <span class="dashboard-eyebrow">RINGKASAN SUPERVISI</span>
                <h2>Selamat datang, <?= $displayName ?></h2>
                <p>Pantau jadwal, proses observasi, dan laporan supervisi dalam satu tempat.</p>
            </div>
            <a class="btn dashboard-hero-button" href="schedules.php">
                <i class="fas fa-plus me-2" aria-hidden="true"></i>Buat supervisi
            </a>
            <i class="fas fa-chalkboard-user dashboard-hero-watermark" aria-hidden="true"></i>
        </section>

        <?php if ($scheduleReminders !== []): ?>
            <section class="alert alert-warning mt-3 mb-0" aria-labelledby="dashboard-reminders-title">
                <h2 class="h6 mb-2" id="dashboard-reminders-title">
                    <i class="fas fa-bell me-2" aria-hidden="true"></i>Pengingat jadwal dalam 24 jam
                </h2>
                <?php foreach ($scheduleReminders as $reminder): ?>
                    <?php $reminderAt = new DateTimeImmutable($reminder['scheduled_at'], new DateTimeZone('Asia/Jakarta')); ?>
                    <p class="mb-1">
                        <?= htmlspecialchars($reminderAt->format('d/m/Y H:i'), ENT_QUOTES, 'UTF-8') ?>
                        · <?= htmlspecialchars($reminder['teacher_name'], ENT_QUOTES, 'UTF-8') ?>
                        · Kelas <?= htmlspecialchars($reminder['class_name'] ?? '-', ENT_QUOTES, 'UTF-8') ?>
                    </p>
                <?php endforeach; ?>
                <a class="small" href="schedules.php#schedule-calendar-title">Buka kalender jadwal</a>
                <p class="small mb-0 mt-1">Pengingat tampil saat Anda membuka aplikasi; belum dikirim melalui email atau WhatsApp.</p>
            </section>
        <?php endif; ?>

        <section class="row g-3 g-xl-4 dashboard-stat-grid" aria-label="Ringkasan supervisi">

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="info-card dashboard-stat-card stat-navy">
                    <span class="dashboard-stat-icon"><i class="fas fa-clipboard-list" aria-hidden="true"></i></span>
                    <div>
                        <p class="dashboard-stat-label">Total supervisi</p>
                        <h2><?= $scheduleSummary['total'] ?></h2>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="info-card dashboard-stat-card stat-blue">
                    <span class="dashboard-stat-icon"><i class="fas fa-users" aria-hidden="true"></i></span>
                    <div>
                        <p class="dashboard-stat-label">Guru terdata</p>
                        <h2><?= $teacherCount ?></h2>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="info-card dashboard-stat-card stat-gold">
                    <span class="dashboard-stat-icon"><i class="fas fa-circle-check" aria-hidden="true"></i></span>
                    <div>
                        <p class="dashboard-stat-label">Supervisi selesai</p>
                        <h2><?= $scheduleSummary['completed'] ?></h2>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-6 col-xl-3">
                <div class="info-card dashboard-stat-card stat-slate">
                    <span class="dashboard-stat-icon"><i class="fas fa-hourglass-half" aria-hidden="true"></i></span>
                    <div>
                        <p class="dashboard-stat-label">Belum selesai</p>
                        <h2><?= $scheduleSummary['unfinished'] ?></h2>
                    </div>
                </div>
            </div>

        </section>

        <div class="row g-3 g-xl-4 mt-1">
            <div class="col-xl-7">
                <section class="dashboard-panel h-100">
                    <div class="dashboard-panel-heading">
                        <div>
                            <h2 class="h5 mb-1">Status supervisi</h2>
                            <p class="text-muted small mb-0">Distribusi seluruh jadwal yang tercatat</p>
                        </div>
                        <span class="dashboard-period-badge">Semua jadwal</span>
                    </div>
                    <div class="dashboard-chart-layout">
                        <div class="status-donut" style="<?= htmlspecialchars($statusDonutStyle, ENT_QUOTES, 'UTF-8') ?>" role="img" aria-label="Status supervisi: <?= $scheduleSummary['completed'] ?> selesai dari <?= $scheduleSummary['total'] ?> jadwal">
                            <div class="status-donut-center">
                                <strong><?= $completionRate ?>%</strong>
                                <span>selesai</span>
                            </div>
                        </div>
                        <div class="status-legend">
                            <?php foreach ($chartStatuses as $chartStatus): ?>
                                <div class="status-legend-row">
                                    <span class="status-legend-label">
                                        <span class="status-legend-dot" style="--legend-color:<?= htmlspecialchars($chartStatus['color'], ENT_QUOTES, 'UTF-8') ?>"></span>
                                        <?= htmlspecialchars($chartStatus['label'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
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
                    <p class="text-muted">Prioritas yang membutuhkan tindakan atau pemantauan Anda.</p>
                    <div class="dashboard-completion-line">
                        <div class="d-flex justify-content-between small mb-2">
                            <span>Jadwal selesai</span>
                            <strong><?= $completionRate ?>%</strong>
                        </div>
                        <div class="progress" role="progressbar" aria-label="Progres penyelesaian supervisi" aria-valuenow="<?= $completionRate ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar" style="width:<?= $completionRate ?>%"></div>
                        </div>
                    </div>
                    <div class="list-group list-group-flush mt-3">
                        <?php if ($dashboardTasks['pending_schedules'] > 0): ?>
                            <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="schedules.php">
                                Tinjau pengajuan jadwal
                                <span class="badge text-bg-warning rounded-pill"><?= $dashboardTasks['pending_schedules'] ?></span>
                            </a>
                        <?php endif; ?>
                        <?php if ($dashboardTasks['pending_lesson_plans'] > 0): ?>
                            <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="observations.php">
                                Tinjau RPP
                                <span class="badge text-bg-warning rounded-pill"><?= $dashboardTasks['pending_lesson_plans'] ?></span>
                            </a>
                        <?php endif; ?>
                        <?php if ($dashboardTasks['incomplete_observations'] > 0): ?>
                            <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="observations.php">
                                Lanjutkan observasi
                                <span class="badge text-bg-primary rounded-pill"><?= $dashboardTasks['incomplete_observations'] ?></span>
                            </a>
                        <?php endif; ?>
                        <?php if ($dashboardTasks['reports_ready'] > 0): ?>
                            <a class="list-group-item list-group-item-action d-flex justify-content-between gap-3 px-0" href="reports.php">
                                Laporan siap dilihat
                                <span class="badge text-bg-success rounded-pill"><?= $dashboardTasks['reports_ready'] ?></span>
                            </a>
                        <?php endif; ?>
                        <?php if (array_sum($dashboardTasks) === 0): ?>
                            <p class="small text-muted mb-0">Belum ada tindakan yang perlu segera dilakukan.</p>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        </div>

        <section class="dashboard-panel dashboard-recent-panel mt-3 mt-xl-4">
            <div class="dashboard-panel-heading">
                <div>
                    <h2 class="h5 mb-1">Progres supervisi yang ditangani</h2>
                    <p class="text-muted small mb-0">RPP dan tiga tahap observasi untuk lima jadwal terakhir</p>
                </div>
                <a class="btn btn-outline-primary btn-sm" href="schedules.php">Lihat semua</a>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle dashboard-table mb-0">
                    <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Nama Guru</th>
                        <th>Progres checklist</th>
                        <th>Langkah berikutnya</th>
                    </tr>
                    </thead>

                    <tbody>

                    <?php if ($supervisionProgress === []): ?>
                        <tr><td colspan="4" class="text-center text-muted py-4">Belum ada jadwal supervisi.</td></tr>
                    <?php else: ?>
                        <?php foreach ($supervisionProgress as $schedule): ?>
                            <?php
                            $lessonPlanStatus = (string) $schedule['lesson_plan_status'];
                            $completedStages = (int) $schedule['completed_stages'];
                            $completedStageKeys = array_fill_keys(
                                explode(',', (string) $schedule['completed_stage_keys']),
                                true
                            );
                            $progressSteps = ($lessonPlanStatus === 'approved' ? 1 : 0) + $completedStages;
                            $progressPercentage = (int) round($progressSteps * 100 / 4);
                            $nextObservationStage = null;
                            foreach ($observationStages as $stageKey => $stageLabel) {
                                if (!isset($completedStageKeys[$stageKey])) {
                                    $nextObservationStage = $stageKey;
                                    break;
                                }
                            }
                            $nextAction = '';
                            $nextActionUrl = '';
                            if ($lessonPlanStatus === 'pending') {
                                $nextAction = 'Tinjau RPP';
                                $nextActionUrl = 'observation.php?schedule_id=' . (int) $schedule['id'];
                            } elseif ($lessonPlanStatus === 'revision_requested') {
                                $nextAction = 'Menunggu revisi guru';
                            } elseif ($lessonPlanStatus !== 'approved') {
                                $nextAction = 'Menunggu RPP dari guru';
                            } elseif ($schedule['status'] === 'completed') {
                                $nextAction = 'Lihat laporan';
                                $nextActionUrl = 'reports.php';
                            } elseif ($nextObservationStage !== null) {
                                $nextAction = 'Lanjut ' . $observationStages[$nextObservationStage];
                                $nextActionUrl = 'observation.php?schedule_id=' . (int) $schedule['id']
                                    . '&stage=' . rawurlencode($nextObservationStage);
                            } else {
                                $nextAction = 'Periksa progres observasi';
                                $nextActionUrl = 'observations.php';
                            }
                            ?>
                            <tr>
                                <td>
                                    <?= htmlspecialchars($schedule['scheduled_at'], ENT_QUOTES, 'UTF-8') ?><br>
                                    <span class="badge rounded-pill <?= $schedule['status'] === 'completed' ? 'text-bg-success' : 'text-bg-primary' ?>">
                                        <?= htmlspecialchars($scheduleStatusLabels[$schedule['status']] ?? $schedule['status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($schedule['teacher_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <div class="small mb-2">
                                        RPP: <?= htmlspecialchars($documentStatusLabels[$lessonPlanStatus] ?? $lessonPlanStatus, ENT_QUOTES, 'UTF-8') ?>
                                        · Observasi: <?= $completedStages ?>/3 tahap
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 mb-2">
                                        <?php foreach ($observationStages as $stageKey => $stageLabel): ?>
                                            <span class="badge <?= isset($completedStageKeys[$stageKey]) ? 'text-bg-success' : 'text-bg-light' ?>">
                                                <?= isset($completedStageKeys[$stageKey]) ? '✓ ' : '' ?><?= htmlspecialchars($stageLabel, ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="progress" role="progressbar" aria-label="Progres supervisi untuk <?= htmlspecialchars($schedule['teacher_name'], ENT_QUOTES, 'UTF-8') ?>" aria-valuenow="<?= $progressPercentage ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar" style="width:<?= $progressPercentage ?>%"></div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($nextActionUrl !== ''): ?>
                                        <a href="<?= htmlspecialchars($nextActionUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($nextAction, ENT_QUOTES, 'UTF-8') ?></a>
                                    <?php else: ?>
                                        <span class="text-muted"><?= htmlspecialchars($nextAction, ENT_QUOTES, 'UTF-8') ?></span>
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