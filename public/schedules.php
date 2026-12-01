<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/schedules.php';
require_once __DIR__ . '/../includes/teacher_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

$isSupervisor = app_user_is_supervisory_role($currentUser);
$teacherProfileStatus = $isSupervisor
    ? null
    : app_require_teacher_profile($pdo, $currentUser);
$teacherId = null;
if (!$isSupervisor) {
    $teacherStatement = $pdo->prepare('SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1');
    $teacherStatement->execute(['user_id' => $currentUser['id']]);
    $teacherId = $teacherStatement->fetchColumn();
    if ($teacherId === false) {
        header('Location: profile.php?setup=1');
        exit;
    }
    $teacherId = (int) $teacherId;
}

$flash = $_SESSION['schedule_flash'] ?? null;
unset($_SESSION['schedule_flash']);
$teachers = [];
if ($isSupervisor) {
    $teachersStatement = $pdo->prepare(
        'SELECT t.id, t.name, t.subject
         FROM teachers t
         WHERE ' . app_supervisor_teacher_scope_sql('t', 'teacher_list_supervisor_id') . '
         ORDER BY t.name ASC'
    );
    $teachersStatement->execute(['teacher_list_supervisor_id' => (int) $currentUser['id']]);
    $teachers = $teachersStatement->fetchAll(PDO::FETCH_ASSOC);
    $statement = $pdo->prepare(
        'SELECT s.id, s.teacher_id, s.class_name, s.academic_year, s.semester,
            s.scheduled_at, s.duration_minutes, s.status, s.review_notes,
                t.name AS teacher_name, t.subject
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE ' . app_supervisor_teacher_scope_sql('t', 'schedule_list_supervisor_id') . '
         ORDER BY
            CASE s.status WHEN \'pending\' THEN 0 WHEN \'approved\' THEN 1 ELSE 2 END,
            s.scheduled_at DESC'
    );
    $statement->execute(['schedule_list_supervisor_id' => (int) $currentUser['id']]);
} else {
    $statement = $pdo->prepare(
        'SELECT s.id, s.teacher_id, s.class_name, s.academic_year, s.semester,
                s.scheduled_at, s.duration_minutes, s.status, s.review_notes,
                t.name AS teacher_name, t.subject
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.teacher_id = :teacher_id
         ORDER BY s.scheduled_at DESC'
    );
    $statement->execute(['teacher_id' => $teacherId]);
}
$schedules = $statement->fetchAll(PDO::FETCH_ASSOC);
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
$appTimezone = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $appTimezone);
$scheduleReminders = app_get_schedule_reminders($pdo, $currentUser, $now);
$minimumDateTime = (new DateTimeImmutable('+5 minutes', $appTimezone))->format('Y-m-d\TH:i');
$requestedMonth = $_GET['month'] ?? $now->format('Y-m');
$monthDate = is_string($requestedMonth) && preg_match('/\A\d{4}-\d{2}\z/', $requestedMonth)
    ? DateTimeImmutable::createFromFormat('!Y-m-d', $requestedMonth . '-01', $appTimezone)
    : false;
$monthErrors = DateTimeImmutable::getLastErrors();
if (
    $monthDate === false
    || ($monthErrors !== false && ($monthErrors['warning_count'] > 0 || $monthErrors['error_count'] > 0))
    || $monthDate->format('Y-m') !== $requestedMonth
) {
    $monthDate = new DateTimeImmutable($now->format('Y-m') . '-01', $appTimezone);
}
$monthStart = $monthDate->setTime(0, 0);
$calendarOffset = (int) $monthStart->format('N') - 1;
$calendarGridStart = $monthStart->modify('-' . $calendarOffset . ' days');
$calendarGridDayCount = (int) (ceil(($calendarOffset + (int) $monthStart->format('t')) / 7) * 7);
$calendarGridEnd = $calendarGridStart->modify('+' . $calendarGridDayCount . ' days');
$calendarParameters = [
    'calendar_start' => $calendarGridStart->format('Y-m-d H:i:s'),
    'calendar_end' => $calendarGridEnd->format('Y-m-d H:i:s'),
];
if ($isSupervisor) {
    $calendarScopeSql = app_supervisor_teacher_scope_sql('t', 'calendar_supervisor_id');
    $calendarParameters['calendar_supervisor_id'] = (int) $currentUser['id'];
} else {
    $calendarScopeSql = 's.teacher_id = :teacher_id';
    $calendarParameters['teacher_id'] = (int) $teacherId;
}
$calendarStatement = $pdo->prepare(
    "SELECT s.id, s.teacher_id, s.class_name, s.scheduled_at, s.duration_minutes, s.status,
            t.name AS teacher_name
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     WHERE $calendarScopeSql
       AND s.status IN ('pending', 'approved', 'completed')
       AND s.scheduled_at >= :calendar_start
       AND s.scheduled_at < :calendar_end
     ORDER BY s.scheduled_at ASC, s.id ASC"
);
$calendarStatement->execute($calendarParameters);
$calendarEvents = [];
foreach ($calendarStatement->fetchAll(PDO::FETCH_ASSOC) as $calendarEvent) {
    $eventDate = substr((string) $calendarEvent['scheduled_at'], 0, 10);
    $calendarEvents[$eventDate][] = $calendarEvent;
}
$calendarWeekdays = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
$monthNames = [
    1 => 'Januari',
    2 => 'Februari',
    3 => 'Maret',
    4 => 'April',
    5 => 'Mei',
    6 => 'Juni',
    7 => 'Juli',
    8 => 'Agustus',
    9 => 'September',
    10 => 'Oktober',
    11 => 'November',
    12 => 'Desember',
];
$previousMonth = $monthStart->modify('-1 month')->format('Y-m');
$nextMonth = $monthStart->modify('+1 month')->format('Y-m');
$canCreateSchedule = $isSupervisor
    ? $teachers !== []
    : $teacherProfileStatus['signature_complete'];
$pageTitle = $isSupervisor ? 'Jadwal Supervisi' : 'Jadwal Saya';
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
    <link rel="stylesheet" href="assets/css/style.css?v=calendar-reminders-20261128">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p><?= $isSupervisor ? 'Sistem Informasi Supervisi Pendidikan' : 'Portal Guru' ?></p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <?php if ($isSupervisor): ?>
                    <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                    <li class="active"><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                    <?php if ($currentUser['role'] === 'supervisor'): ?>
                        <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                    <?php endif; ?>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <?php else: ?>
                    <li><a href="teacher/dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                    <li class="active"><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="teacher/supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan Saya</a></li>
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
                    <span class="text-muted"><?= $isSupervisor ? 'Buat jadwal dan tinjau permintaan guru.' : 'Ajukan waktu supervisi dan pantau statusnya.' ?></span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $currentUser['role'] === 'principal' ? 'Kepala Sekolah · Supervisor' : ($isSupervisor ? 'Supervisor' : 'Guru') ?></span></div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>

            <?php if ($scheduleReminders !== []): ?>
                <section class="alert alert-warning mt-4 mb-0" aria-labelledby="schedule-reminders-title">
                    <h2 class="h6 mb-2" id="schedule-reminders-title">
                        <i class="fas fa-bell me-2" aria-hidden="true"></i>Pengingat jadwal dalam 24 jam
                    </h2>
                    <?php foreach ($scheduleReminders as $reminder): ?>
                        <?php $reminderAt = new DateTimeImmutable($reminder['scheduled_at'], $appTimezone); ?>
                        <p class="mb-1">
                            <strong><?= $escape($reminderAt->format('d/m/Y H:i')) ?></strong>
                            <?php if ($isSupervisor): ?> · <?= $escape($reminder['teacher_name']) ?><?php endif; ?>
                            · Kelas <?= $escape($reminder['class_name'] ?? '-') ?>
                            · <?= (int) $reminder['duration_minutes'] ?> menit
                        </p>
                    <?php endforeach; ?>
                    <p class="small mb-0 mt-2">Pengingat tampil saat Anda membuka aplikasi; belum dikirim melalui email atau WhatsApp.</p>
                </section>
            <?php endif; ?>

            <section class="panel-card mt-4" aria-labelledby="schedule-calendar-title">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <h2 class="h5 mb-1" id="schedule-calendar-title">Kalender supervisi</h2>
                        <p class="text-muted small mb-0">Jadwal menunggu, disetujui, dan selesai. Durasi default: 60 menit.</p>
                    </div>
                    <nav class="d-flex align-items-center gap-2" aria-label="Navigasi bulan kalender">
                        <a class="btn btn-outline-secondary btn-sm" href="schedules.php?month=<?= $escape($previousMonth) ?>" aria-label="Bulan sebelumnya">
                            <i class="fas fa-chevron-left" aria-hidden="true"></i>
                        </a>
                        <strong class="text-nowrap"><?= $monthNames[(int) $monthStart->format('n')] ?> <?= $escape($monthStart->format('Y')) ?></strong>
                        <a class="btn btn-outline-secondary btn-sm" href="schedules.php?month=<?= $escape($nextMonth) ?>" aria-label="Bulan berikutnya">
                            <i class="fas fa-chevron-right" aria-hidden="true"></i>
                        </a>
                    </nav>
                </div>
                <div class="schedule-calendar-scroll">
                    <table class="table table-bordered schedule-calendar mb-0">
                        <thead>
                            <tr>
                                <?php foreach ($calendarWeekdays as $weekday): ?>
                                    <th scope="col"><?= $escape($weekday) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php for ($week = 0; $week < $calendarGridDayCount / 7; $week++): ?>
                                <tr>
                                    <?php for ($day = 0; $day < 7; $day++): ?>
                                        <?php
                                        $calendarDay = $calendarGridStart->modify('+' . (($week * 7) + $day) . ' days');
                                        $dayKey = $calendarDay->format('Y-m-d');
                                        $dayEvents = $calendarEvents[$dayKey] ?? [];
                                        ?>
                                        <td class="<?= $calendarDay->format('m') !== $monthStart->format('m') ? 'schedule-calendar-outside' : '' ?>">
                                            <span class="schedule-calendar-day"><?= $escape($calendarDay->format('j')) ?></span>
                                            <?php foreach (array_slice($dayEvents, 0, 3) as $event): ?>
                                                <?php
                                                $eventAt = new DateTimeImmutable($event['scheduled_at'], $appTimezone);
                                                $eventLabel = $isSupervisor
                                                    ? $event['teacher_name']
                                                    : ($event['class_name'] ?: 'Supervisi');
                                                $eventStatusClass = $event['status'] === 'approved'
                                                    ? 'text-bg-primary'
                                                    : ($event['status'] === 'completed' ? 'text-bg-success' : 'text-bg-secondary');
                                                ?>
                                                <div class="schedule-calendar-event <?= $eventStatusClass ?>" title="<?= $escape($eventLabel . ' · ' . $eventAt->format('H:i') . ' · ' . $event['duration_minutes'] . ' menit') ?>">
                                                    <span><?= $escape($eventAt->format('H:i')) ?></span>
                                                    <span class="text-truncate"><?= $escape($eventLabel) ?></span>
                                                </div>
                                            <?php endforeach; ?>
                                            <?php if (count($dayEvents) > 3): ?>
                                                <span class="schedule-calendar-more">+<?= count($dayEvents) - 3 ?> jadwal</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endfor; ?>
                                </tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap gap-3 small text-muted mt-3" aria-label="Keterangan status kalender">
                    <span><span class="badge text-bg-secondary">&nbsp;</span> Menunggu tinjauan</span>
                    <span><span class="badge text-bg-primary">&nbsp;</span> Disetujui</span>
                    <span><span class="badge text-bg-success">&nbsp;</span> Selesai</span>
                </div>
            </section>

            <div class="row g-4 mt-1">
                <section class="<?= $isSupervisor ? 'col-lg-4' : 'col-lg-5' ?>">
                    <div class="panel-card">
                        <h2 class="h5 mb-3"><?= $isSupervisor ? 'Buat Jadwal Langsung' : 'Ajukan Jadwal' ?></h2>
                        <?php if (!$isSupervisor && !$teacherProfileStatus['signature_complete']): ?>
                            <div class="alert alert-info" role="status">
                                Untuk mengirim pengajuan jadwal, tanda tangan dan persetujuan penggunaannya wajib diisi.
                                <a href="profile.php?setup=signature">Lengkapi di profil</a>.
                            </div>
                        <?php endif; ?>
                        <p class="text-muted">
                            <?= $isSupervisor
                                ? 'Jadwal langsung dibuat dengan status disetujui.'
                                : 'Pengajuan akan berstatus menunggu hingga ditinjau supervisor.' ?>
                        </p>
                        <form method="post" action="../actions/schedules.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="<?= $isSupervisor ? 'create_direct' : 'create_request' ?>">
                            <?php if ($isSupervisor): ?>
                                <div class="mb-3">
                                    <label class="form-label" for="teacher_id">Guru</label>
                                    <select class="form-select" id="teacher_id" name="teacher_id" required>
                                        <option value="">Pilih guru</option>
                                        <?php foreach ($teachers as $teacher): ?>
                                            <option value="<?= (int) $teacher['id'] ?>">
                                                <?= $escape($teacher['name']) ?><?= $teacher['subject'] ? ' · ' . $escape($teacher['subject']) : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if ($teachers === []): ?>
                                        <div class="form-text text-danger">Tambahkan data guru terlebih dahulu.</div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <div class="mb-3">
                                <label class="form-label" for="class_name">Kelas yang disupervisi</label>
                                <input class="form-control" id="class_name" name="class_name" maxlength="50" placeholder="Contoh: VIII-A" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="academic_year">Tahun ajaran</label>
                                <input class="form-control" id="academic_year" name="academic_year" maxlength="9" pattern="[0-9]{4}/[0-9]{4}" placeholder="2026/2027" aria-describedby="academic_year_help" required>
                                <div class="form-text" id="academic_year_help">Format: YYYY/YYYY, misalnya 2026/2027.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="semester">Semester</label>
                                <select class="form-select" id="semester" name="semester" required>
                                    <option value="">Pilih semester</option>
                                    <option value="Ganjil">Ganjil</option>
                                    <option value="Genap">Genap</option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="scheduled_at">Tanggal dan waktu</label>
                                <input class="form-control" type="datetime-local" id="scheduled_at" name="scheduled_at" min="<?= $escape($minimumDateTime) ?>" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="duration_minutes">Durasi</label>
                                <select class="form-select" id="duration_minutes" name="duration_minutes" required>
                                    <option value="30">30 menit</option>
                                    <option value="45">45 menit</option>
                                    <option value="60" selected>60 menit (default)</option>
                                    <option value="90">90 menit</option>
                                </select>
                            </div>
                            <button class="btn btn-success" type="submit" <?= $canCreateSchedule ? '' : 'disabled' ?>>
                                <?= $isSupervisor ? 'Buat Jadwal' : 'Kirim Pengajuan' ?>
                            </button>
                        </form>
                    </div>
                </section>

                <section class="<?= $isSupervisor ? 'col-lg-8' : 'col-lg-7' ?>">
                    <div class="panel-card">
                        <h2 class="h5 mb-3"><?= $isSupervisor ? 'Daftar Jadwal dan Pengajuan' : 'Jadwal Saya' ?></h2>
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <?php if ($isSupervisor): ?><th>Guru</th><?php endif; ?>
                                        <th>Waktu</th>
                                        <th>Status</th>
                                        <?php if ($isSupervisor): ?><th>Catatan / Aksi</th><?php else: ?><th>Catatan</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($schedules === []): ?>
                                        <tr><td colspan="<?= $isSupervisor ? '4' : '3' ?>" class="text-center text-muted py-4">Belum ada jadwal supervisi.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($schedules as $schedule): ?>
                                            <tr id="schedule-<?= (int) $schedule['id'] ?>">
                                                <?php if ($isSupervisor): ?>
                                                    <td><?= $escape($schedule['teacher_name']) ?><?php if ($schedule['subject']): ?><br><small class="text-muted"><?= $escape($schedule['subject']) ?></small><?php endif; ?></td>
                                                <?php endif; ?>
                                                <td>
                                                    <?= $escape((new DateTimeImmutable($schedule['scheduled_at'], $appTimezone))->format('d/m/Y H:i')) ?>
                                                    <br><small class="text-muted"><?= (int) $schedule['duration_minutes'] ?> menit</small>
                                                    <?php if (!empty($schedule['class_name']) || !empty($schedule['academic_year']) || !empty($schedule['semester'])): ?>
                                                        <br><small class="text-muted">
                                                            <?= $schedule['class_name'] !== null ? 'Kelas ' . $escape($schedule['class_name']) : '' ?>
                                                            <?= $schedule['class_name'] !== null && ($schedule['academic_year'] !== null || $schedule['semester'] !== null) ? ' · ' : '' ?>
                                                            <?= $escape($schedule['academic_year'] ?? '') ?>
                                                            <?= $schedule['semester'] !== null ? ' · Semester ' . $escape($schedule['semester']) : '' ?>
                                                        </small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= $escape($statusLabels[$schedule['status']] ?? $schedule['status']) ?></td>
                                                <td>
                                                    <?php if ($isSupervisor && $schedule['status'] === 'pending'): ?>
                                                        <form method="post" action="../actions/schedules.php">
                                                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                                            <input type="hidden" name="schedule_id" value="<?= (int) $schedule['id'] ?>">
                                                            <div class="mb-2">
                                                                <input class="form-control form-control-sm" name="review_notes" maxlength="2000" placeholder="Catatan (opsional)" aria-label="Catatan tinjauan">
                                                            </div>
                                                            <button class="btn btn-sm btn-success" name="action" value="approve" type="submit">Setujui</button>
                                                            <button class="btn btn-sm btn-outline-danger" name="action" value="reject" type="submit">Tolak</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <?= $escape($schedule['review_notes'] ?: '-') ?>
                                                        <?php if (!$isSupervisor && in_array($schedule['status'], ['approved', 'completed'], true)): ?>
                                                            <br><a href="teacher/supervision-documents.php?schedule_id=<?= (int) $schedule['id'] ?>">Kelola dokumen supervisi</a>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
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
