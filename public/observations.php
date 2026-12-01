<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/supervisor_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

app_require_supervisor_signature($pdo, $currentUser);

$schedulesStatement = $pdo->prepare(
    'SELECT s.id, s.scheduled_at, s.status, t.name AS teacher_name, t.subject,
            (SELECT COUNT(*) FROM observations o WHERE o.schedule_id = s.id) AS stage_count
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     WHERE s.status IN (\'approved\', \'completed\')
       AND ' . app_supervisor_teacher_scope_sql('t', 'observations_supervisor_id') . '
     ORDER BY s.scheduled_at DESC, s.id DESC'
);
$schedulesStatement->execute(['observations_supervisor_id' => (int) $currentUser['id']]);
$schedules = $schedulesStatement->fetchAll(PDO::FETCH_ASSOC);
$completedStages = [];
if ($schedules !== []) {
    $scheduleIds = array_map(
        static function (array $schedule): int {
            return (int) $schedule['id'];
        },
        $schedules
    );
    $scheduleIdList = implode(',', $scheduleIds);
    $stageStatement = $pdo->query(
        'SELECT schedule_id, stage
         FROM observations
         WHERE schedule_id IN (' . $scheduleIdList . ')'
    );
    foreach ($stageStatement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $completedStages[(int) $row['schedule_id']][$row['stage']] = true;
    }
}
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$statusLabels = [
    'approved' => 'Disetujui',
    'completed' => 'Selesai',
];
$stageLabels = [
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
    <title>Observasi | SI-SUPERVISI</title>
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
                <p>Sistem Informasi<br>Supervisi Pendidikan</p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li class="active"><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                <?php if ($currentUser['role'] === 'supervisor'): ?>
                    <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                <?php endif; ?>
                <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan</a></li>
                <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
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
                    <h1 class="h4 mb-0">Observasi dan Penilaian</h1>
                    <span class="text-muted">Pilih jadwal yang sudah disetujui untuk mencatat tiga tahap observasi.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $currentUser['role'] === 'principal' ? 'Kepala Sekolah · Supervisor' : 'Supervisor' ?></span></div>
                </div>
            </div>

            <div class="alert alert-info mt-4" role="note">
                Jadwal berubah menjadi Selesai setelah Pra-observasi, Observasi kelas, dan Tindak lanjut tersimpan.
            </div>

            <section class="panel-card mt-4">
                <h2 class="h5 mb-3">Jadwal Siap Diobservasi</h2>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Waktu Jadwal</th>
                                <th>Guru</th>
                                <th>Mata Pelajaran</th>
                                <th>Tahap</th>
                                <th>Status Jadwal</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($schedules === []): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">
                                        Belum ada jadwal disetujui. Buat jadwal atau setujui pengajuan dari halaman
                                        <a href="schedules.php">Jadwal Supervisi</a>.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($schedules as $schedule): ?>
                                    <tr>
                                        <td><?= $escape($schedule['scheduled_at']) ?></td>
                                        <td><?= $escape($schedule['teacher_name']) ?></td>
                                        <td><?= $escape($schedule['subject'] ?? '-') ?></td>
                                        <td>
                                            <?php foreach ($stageLabels as $stageKey => $label): ?>
                                                <?php $stageExists = isset($completedStages[(int) $schedule['id']][$stageKey]); ?>
                                                <span class="badge <?= $stageExists ? 'bg-success' : 'bg-secondary' ?> me-1 mb-1">
                                                    <?= $escape($label) ?><?= $stageExists ? ' (tersimpan)' : '' ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </td>
                                        <td><?= $escape($statusLabels[$schedule['status']] ?? $schedule['status']) ?></td>
                                        <td>
                                            <a class="btn btn-sm btn-outline-success" href="observation.php?schedule_id=<?= (int) $schedule['id'] ?>">
                                                <?= (int) $schedule['stage_count'] === 3 ? 'Lihat / Ubah' : 'Isi Observasi' ?>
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
