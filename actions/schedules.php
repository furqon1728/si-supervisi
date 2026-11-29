<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_auth();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/schedules.php';
require_once __DIR__ . '/../includes/teacher_profile.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$action = $_POST['action'] ?? '';
if ($currentUser['role'] === 'teacher') {
    app_require_teacher_profile($pdo, $currentUser, $action === 'create_request');
}
$flash = static function (string $type, string $message): void {
    $_SESSION['schedule_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ../public/schedules.php');
    exit;
};
$identityFlash = static function (string $type, string $message, int $scheduleId): void {
    $_SESSION['schedule_identity_flash'] = [
        'type' => $type,
        'message' => $message,
        'schedule_id' => $scheduleId,
    ];
    header('Location: ../public/observation.php?schedule_id=' . $scheduleId);
    exit;
};
$validateIdentity = static function ($classNameValue, $academicYearValue, $semesterValue): array {
    if (!is_string($classNameValue) || !is_string($academicYearValue) || !is_string($semesterValue)) {
        return ['error' => 'Data identitas supervisi tidak valid.'];
    }

    $className = trim($classNameValue);
    $academicYear = trim($academicYearValue);
    $semester = trim($semesterValue);
    $classNameLength = function_exists('mb_strlen')
        ? mb_strlen($className, 'UTF-8')
        : strlen($className);
    if ($className === '' || $classNameLength > 50) {
        return ['error' => 'Kelas wajib diisi dan maksimal 50 karakter.'];
    }
    if (!preg_match('/\A\d{4}\/\d{4}\z/', $academicYear)) {
        return ['error' => 'Tahun ajaran harus menggunakan format YYYY/YYYY, misalnya 2026/2027.'];
    }
    if (!in_array($semester, ['Ganjil', 'Genap'], true)) {
        return ['error' => 'Pilih semester Ganjil atau Genap.'];
    }

    return [
        'error' => '',
        'class_name' => $className,
        'academic_year' => $academicYear,
        'semester' => $semester,
    ];
};
$parseDateTime = static function ($value): ?string {
    if (!is_string($value)) {
        return null;
    }
    $timezone = new DateTimeZone('Asia/Jakarta');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d\TH:i') !== $value
        || $date <= new DateTimeImmutable('now', $timezone)
    ) {
        return null;
    }

    return $date->format('Y-m-d H:i:s');
};
$scheduledAt = $parseDateTime($_POST['scheduled_at'] ?? null);

if ($action === 'update_identity') {
    if ($currentUser['role'] !== 'supervisor') {
        http_response_code(403);
        exit('Hanya supervisor yang dapat mengubah identitas supervisi.');
    }
    $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($scheduleId === false || $scheduleId === null) {
        http_response_code(400);
        exit('ID jadwal tidak valid.');
    }
    $identity = $validateIdentity(
        $_POST['class_name'] ?? null,
        $_POST['academic_year'] ?? null,
        $_POST['semester'] ?? null
    );
    if ($identity['error'] !== '') {
        $identityFlash('danger', $identity['error'], (int) $scheduleId);
    }

    $pdo->beginTransaction();
    $scheduleStatement = $pdo->prepare(
        "UPDATE schedules
         SET class_name = :class_name, academic_year = :academic_year, semester = :semester
         WHERE id = :id
           AND reviewed_by_user_id = :reviewed_by_user_id
           AND status IN ('approved', 'completed')"
    );
    $scheduleStatement->execute([
        'class_name' => $identity['class_name'],
        'academic_year' => $identity['academic_year'],
        'semester' => $identity['semester'],
        'id' => $scheduleId,
        'reviewed_by_user_id' => $currentUser['id'],
    ]);
    if ($scheduleStatement->rowCount() === 0) {
        $existsStatement = $pdo->prepare(
            "SELECT COUNT(*)
             FROM schedules
             WHERE id = :id
               AND reviewed_by_user_id = :reviewed_by_user_id
               AND status IN ('approved', 'completed')"
        );
        $existsStatement->execute([
            'id' => $scheduleId,
            'reviewed_by_user_id' => $currentUser['id'],
        ]);
        if ((int) $existsStatement->fetchColumn() === 0) {
            $pdo->rollBack();
            http_response_code(404);
            exit('Jadwal tidak ditemukan atau bukan tanggung jawab Anda.');
        }
    } else {
        app_write_audit_log(
            $pdo,
            $currentUser,
            'schedule.identity_updated',
            'schedule',
            (int) $scheduleId,
            'Identitas jadwal supervisi diperbarui.'
        );
    }
    $pdo->commit();
    $identityFlash('success', 'Identitas supervisi berhasil disimpan.', (int) $scheduleId);
}

if (in_array($action, ['create_request', 'create_direct'], true)) {
    if (($action === 'create_request' && $currentUser['role'] !== 'teacher')
        || ($action === 'create_direct' && $currentUser['role'] !== 'supervisor')) {
        http_response_code(403);
        exit('Anda tidak memiliki izin untuk membuat jadwal dengan cara ini.');
    }
    if ($scheduledAt === null) {
        $flash('danger', 'Pilih tanggal dan waktu mendatang yang valid.');
    }
    $durationMinutes = filter_var(
        $_POST['duration_minutes'] ?? '60',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($durationMinutes === false || !in_array($durationMinutes, [30, 45, 60, 90], true)) {
        $flash('danger', 'Durasi jadwal tidak valid.');
    }
    $durationMinutes = (int) $durationMinutes;
    $scheduledStart = new DateTimeImmutable($scheduledAt, new DateTimeZone('Asia/Jakarta'));
    $scheduledEnd = $scheduledStart
        ->modify('+' . $durationMinutes . ' minutes')
        ->format('Y-m-d H:i:s');
    $identity = $validateIdentity(
        $_POST['class_name'] ?? null,
        $_POST['academic_year'] ?? null,
        $_POST['semester'] ?? null
    );
    if ($identity['error'] !== '') {
        $flash('danger', $identity['error']);
    }

    if ($action === 'create_request') {
        $teacherStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
        );
        $teacherStatement->execute(['user_id' => $currentUser['id']]);
        $teacherId = $teacherStatement->fetchColumn();
        if ($teacherId === false) {
            http_response_code(409);
            exit('Akun guru belum ditautkan ke data guru. Hubungi administrator.');
        }

        $teacherId = (int) $teacherId;
        $pdo->beginTransaction();
        $conflict = null;
        try {
            $lockTeacher = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
            $lockTeacher->execute(['id' => $teacherId]);
            $conflict = app_find_schedule_conflict(
                $pdo,
                $teacherId,
                null,
                $scheduledStart->format('Y-m-d H:i:s'),
                $scheduledEnd
            );
            if ($conflict === null) {
                $statement = $pdo->prepare(
                    'INSERT INTO schedules
                        (teacher_id, class_name, academic_year, semester, scheduled_at, duration_minutes, status)
                     VALUES
                        (:teacher_id, :class_name, :academic_year, :semester, :scheduled_at, :duration_minutes, \'pending\')'
                );
                $statement->execute([
                    'teacher_id' => $teacherId,
                    'class_name' => $identity['class_name'],
                    'academic_year' => $identity['academic_year'],
                    'semester' => $identity['semester'],
                    'scheduled_at' => $scheduledAt,
                    'duration_minutes' => $durationMinutes,
                ]);
                $scheduleId = (int) $pdo->lastInsertId();
                app_write_audit_log(
                    $pdo,
                    $currentUser,
                    'schedule.requested',
                    'schedule',
                    $scheduleId,
                    'Guru mengajukan jadwal supervisi.'
                );
                app_notify_active_supervisors(
                    $pdo,
                    'schedule.requested',
                    'Pengajuan jadwal baru',
                    'Pengajuan jadwal dari ' . $currentUser['name'] . ' menunggu tinjauan.',
                    'schedules.php#schedule-' . $scheduleId,
                    'schedule',
                    $scheduleId
                );
                $pdo->commit();
            }
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        if ($conflict !== null) {
            $flash('warning', 'Jadwal bentrok dengan jadwal lain untuk guru ini. Pilih waktu berbeda.');
        }
        $flash('success', 'Pengajuan jadwal berhasil dikirim dan menunggu tinjauan supervisor.');
    }

    $teacherId = filter_var($_POST['teacher_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($teacherId === false || $teacherId === null) {
        $flash('danger', 'Pilih data guru yang valid.');
    }
    $teacherStatement = $pdo->prepare('SELECT id, user_id FROM teachers WHERE id = :id LIMIT 1');
    $teacherStatement->execute(['id' => $teacherId]);
    $teacher = $teacherStatement->fetch(PDO::FETCH_ASSOC);
    if ($teacher === false) {
        $flash('danger', 'Data guru tidak ditemukan.');
    }

    $teacherId = (int) $teacherId;
    $pdo->beginTransaction();
    $conflict = null;
    try {
        $lockTeacher = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
        $lockTeacher->execute(['id' => $teacherId]);
        $lockSupervisor = $pdo->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE');
        $lockSupervisor->execute(['id' => $currentUser['id']]);
        $conflict = app_find_schedule_conflict(
            $pdo,
            $teacherId,
            (int) $currentUser['id'],
            $scheduledStart->format('Y-m-d H:i:s'),
            $scheduledEnd
        );
        if ($conflict === null) {
            $statement = $pdo->prepare(
                'INSERT INTO schedules
                    (teacher_id, class_name, academic_year, semester, scheduled_at,
                     duration_minutes, status, reviewed_by_user_id, reviewed_at)
                 VALUES
                    (:teacher_id, :class_name, :academic_year, :semester, :scheduled_at,
                     :duration_minutes, \'approved\', :reviewed_by_user_id, NOW())'
            );
            $statement->execute([
                'teacher_id' => $teacherId,
                'class_name' => $identity['class_name'],
                'academic_year' => $identity['academic_year'],
                'semester' => $identity['semester'],
                'scheduled_at' => $scheduledAt,
                'duration_minutes' => $durationMinutes,
                'reviewed_by_user_id' => $currentUser['id'],
            ]);
            $scheduleId = (int) $pdo->lastInsertId();
            app_write_audit_log(
                $pdo,
                $currentUser,
                'schedule.created',
                'schedule',
                $scheduleId,
                'Supervisor membuat jadwal supervisi yang disetujui.'
            );
            if ($teacher['user_id'] !== null) {
                app_create_notification(
                    $pdo,
                    (int) $teacher['user_id'],
                    'schedule.created',
                    'Jadwal supervisi dibuat',
                    'Supervisor membuat jadwal supervisi yang telah disetujui.',
                    'schedules.php#schedule-' . $scheduleId,
                    'schedule',
                    $scheduleId
                );
            }
            $pdo->commit();
        }
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    if ($conflict !== null) {
        $message = $conflict['resource'] === 'supervisor'
            ? 'Waktu tersebut bertabrakan dengan jadwal lain yang ditangani supervisor ini.'
            : 'Jadwal bentrok dengan jadwal lain untuk guru ini. Pilih waktu berbeda.';
        $flash('warning', $message);
    }
    $flash('success', 'Jadwal supervisi berhasil dibuat.');
}

if (in_array($action, ['approve', 'reject'], true)) {
    if ($currentUser['role'] !== 'supervisor') {
        http_response_code(403);
        exit('Hanya supervisor yang dapat meninjau pengajuan jadwal.');
    }
    $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($scheduleId === false || $scheduleId === null) {
        http_response_code(400);
        exit('ID jadwal tidak valid.');
    }
    $notes = $_POST['review_notes'] ?? '';
    if (!is_string($notes) || strlen($notes) > 2000) {
        $flash('danger', 'Catatan tinjauan maksimal 2000 karakter.');
    }
    $notes = trim($notes);
    $reviewNotes = $notes !== '' ? $notes : null;
    if ($action === 'approve') {
        $pendingStatement = $pdo->prepare(
            'SELECT teacher_id
             FROM schedules
             WHERE id = :id AND status = \'pending\''
        );
        $pendingStatement->execute(['id' => $scheduleId]);
        $teacherId = $pendingStatement->fetchColumn();
        if ($teacherId === false) {
            $flash('warning', 'Pengajuan tidak ditemukan atau sudah ditinjau sebelumnya.');
        }
        $teacherId = (int) $teacherId;
        $pdo->beginTransaction();
        $conflict = null;
        $scheduleMissing = false;
        try {
            $lockTeacher = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
            $lockTeacher->execute(['id' => $teacherId]);
            $lockSupervisor = $pdo->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE');
            $lockSupervisor->execute(['id' => $currentUser['id']]);
            $lockedScheduleStatement = $pdo->prepare(
                'SELECT s.teacher_id, s.scheduled_at, s.duration_minutes, t.user_id AS teacher_user_id
                 FROM schedules s
                 JOIN teachers t ON t.id = s.teacher_id
                 WHERE s.id = :id AND s.status = \'pending\'
                 FOR UPDATE'
            );
            $lockedScheduleStatement->execute(['id' => $scheduleId]);
            $pendingSchedule = $lockedScheduleStatement->fetch(PDO::FETCH_ASSOC);
            if ($pendingSchedule === false) {
                $scheduleMissing = true;
            } else {
                $scheduleStart = new DateTimeImmutable(
                    $pendingSchedule['scheduled_at'],
                    new DateTimeZone('Asia/Jakarta')
                );
                $scheduleEnd = $scheduleStart
                    ->modify('+' . (int) $pendingSchedule['duration_minutes'] . ' minutes')
                    ->format('Y-m-d H:i:s');
                $conflict = app_find_schedule_conflict(
                    $pdo,
                    (int) $pendingSchedule['teacher_id'],
                    (int) $currentUser['id'],
                    $scheduleStart->format('Y-m-d H:i:s'),
                    $scheduleEnd,
                    (int) $scheduleId
                );
                if ($conflict === null) {
                    $statement = $pdo->prepare(
                        'UPDATE schedules
                         SET status = \'approved\',
                             reviewed_by_user_id = :reviewed_by_user_id,
                             reviewed_at = NOW(),
                             review_notes = :review_notes
                         WHERE id = :id AND status = \'pending\''
                    );
                    $statement->execute([
                        'reviewed_by_user_id' => $currentUser['id'],
                        'review_notes' => $reviewNotes,
                        'id' => $scheduleId,
                    ]);
                    app_write_audit_log(
                        $pdo,
                        $currentUser,
                        'schedule.approved',
                        'schedule',
                        (int) $scheduleId,
                        'Pengajuan jadwal disetujui.'
                    );
                    if ($pendingSchedule['teacher_user_id'] !== null) {
                        app_create_notification(
                            $pdo,
                            (int) $pendingSchedule['teacher_user_id'],
                            'schedule.approved',
                            'Pengajuan jadwal disetujui',
                            'Pengajuan jadwal supervisi Anda telah disetujui.',
                            'schedules.php#schedule-' . $scheduleId,
                            'schedule',
                            (int) $scheduleId
                        );
                    }
                    $pdo->commit();
                }
            }
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        if ($scheduleMissing) {
            $flash('warning', 'Pengajuan tidak ditemukan atau sudah ditinjau sebelumnya.');
        }
        if ($conflict !== null) {
            $message = $conflict['resource'] === 'supervisor'
                ? 'Jadwal tidak dapat disetujui karena bertabrakan dengan jadwal lain yang Anda tangani.'
                : 'Jadwal tidak dapat disetujui karena bertabrakan dengan jadwal lain untuk guru ini.';
            $flash('warning', $message);
        }
    } else {
        $pdo->beginTransaction();
        $pendingStatement = $pdo->prepare(
            'SELECT t.user_id
             FROM schedules s
             JOIN teachers t ON t.id = s.teacher_id
             WHERE s.id = :id AND s.status = \'pending\'
             LIMIT 1
             FOR UPDATE'
        );
        $pendingStatement->execute(['id' => $scheduleId]);
        $teacherUserId = $pendingStatement->fetchColumn();
        if ($teacherUserId === false) {
            $pdo->rollBack();
            $flash('warning', 'Pengajuan tidak ditemukan atau sudah ditinjau sebelumnya.');
        }
        $statement = $pdo->prepare(
            'UPDATE schedules
             SET status = \'rejected\',
                 reviewed_by_user_id = :reviewed_by_user_id,
                 reviewed_at = NOW(),
                 review_notes = :review_notes
             WHERE id = :id AND status = \'pending\''
        );
        $statement->execute([
            'reviewed_by_user_id' => $currentUser['id'],
            'review_notes' => $reviewNotes,
            'id' => $scheduleId,
        ]);
        if ($statement->rowCount() !== 1) {
            $pdo->rollBack();
            $flash('warning', 'Pengajuan tidak ditemukan atau sudah ditinjau sebelumnya.');
        }
        app_write_audit_log(
            $pdo,
            $currentUser,
            'schedule.rejected',
            'schedule',
            (int) $scheduleId,
            'Pengajuan jadwal ditolak.'
        );
        if ($teacherUserId !== null) {
            app_create_notification(
                $pdo,
                (int) $teacherUserId,
                'schedule.rejected',
                'Pengajuan jadwal ditolak',
                'Pengajuan jadwal supervisi Anda ditolak. Lihat catatan tinjauan pada jadwal.',
                'schedules.php#schedule-' . $scheduleId,
                'schedule',
                (int) $scheduleId
            );
        }
        $pdo->commit();
    }
    $flash('success', $action === 'approve' ? 'Pengajuan jadwal disetujui.' : 'Pengajuan jadwal ditolak.');
}

http_response_code(400);
exit('Aksi jadwal tidak valid.');
