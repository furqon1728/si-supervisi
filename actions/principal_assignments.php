<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}
if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}
$flash = static function (string $type, string $message): void {
    $_SESSION['principal_assignment_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ../public/principal/assignments.php');
    exit;
};
$action = $_POST['action'] ?? '';
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
$validDate = static function ($value): bool {
    if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
};

if ($action === 'create') {
    $teacherId = filter_var($_POST['teacher_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $supervisorId = filter_var($_POST['supervisor_user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $startsOn = $_POST['starts_on'] ?? null;
    $endsOn = $_POST['ends_on'] ?? '';
    if (
        $teacherId === false || $teacherId === null
        || $supervisorId === false || $supervisorId === null
        || !$validDate($startsOn)
        || ($endsOn !== '' && !$validDate($endsOn))
        || ($endsOn !== '' && $endsOn < $startsOn)
        || ($endsOn !== '' && $endsOn < $today)
    ) {
        $flash('danger', 'Guru, supervisor, dan periode penugasan harus valid.');
    }
    $endsOn = $endsOn === '' ? null : $endsOn;

    $pdo->beginTransaction();
    $teacherLock = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
    $teacherLock->execute(['id' => $teacherId]);
    if ($teacherLock->fetchColumn() === false) {
        $pdo->rollBack();
        $flash('danger', 'Data guru tidak ditemukan.');
    }
    $supervisorLock = $pdo->prepare(
        "SELECT id FROM users
         WHERE id = :id AND role IN ('supervisor', 'principal') AND is_active = 1
         FOR UPDATE"
    );
    $supervisorLock->execute(['id' => $supervisorId]);
    if ($supervisorLock->fetchColumn() === false) {
        $pdo->rollBack();
        $flash('danger', 'Akun Supervisor atau Kepala Sekolah tidak aktif atau tidak ditemukan.');
    }
    $overlap = $pdo->prepare(
        "SELECT id
         FROM supervisor_teacher_assignments
         WHERE teacher_id = :teacher_id
           AND is_active = 1
           AND starts_on <= COALESCE(:ends_on, '9999-12-31')
           AND (ends_on IS NULL OR ends_on >= :starts_on)
         LIMIT 1
         FOR UPDATE"
    );
    $overlap->execute([
        'teacher_id' => $teacherId,
        'ends_on' => $endsOn,
        'starts_on' => $startsOn,
    ]);
    if ($overlap->fetchColumn() !== false) {
        $pdo->rollBack();
        $flash('warning', 'Guru sudah memiliki penugasan Supervisor pada periode tersebut. Akhiri atau sesuaikan periode penugasan yang ada sebelum membuat penugasan baru.');
    }
    $insert = $pdo->prepare(
        'INSERT INTO supervisor_teacher_assignments
            (supervisor_user_id, teacher_id, assigned_by_user_id, starts_on, ends_on)
         VALUES (:supervisor_user_id, :teacher_id, :assigned_by_user_id, :starts_on, :ends_on)'
    );
    $insert->execute([
        'supervisor_user_id' => $supervisorId,
        'teacher_id' => $teacherId,
        'assigned_by_user_id' => $currentUser['id'],
        'starts_on' => $startsOn,
        'ends_on' => $endsOn,
    ]);
    $assignmentId = (int) $pdo->lastInsertId();
    app_write_audit_log($pdo, $currentUser, 'assignment.created', 'assignment', $assignmentId, 'Penugasan Supervisor–Guru dibuat.');
    $pdo->commit();
    $flash('success', 'Penugasan Supervisor–Guru berhasil dibuat.');
}

if ($action === 'update_end_date') {
    $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $endsOn = $_POST['ends_on'] ?? '';
    if (
        $assignmentId === false || $assignmentId === null
        || !is_string($endsOn)
        || ($endsOn !== '' && !$validDate($endsOn))
        || ($endsOn !== '' && $endsOn < $today)
    ) {
        $flash('danger', 'ID penugasan atau tanggal akhir tidak valid.');
    }
    $endsOn = $endsOn === '' ? null : $endsOn;

    $assignmentLookup = $pdo->prepare(
        'SELECT teacher_id
         FROM supervisor_teacher_assignments
         WHERE id = :id AND is_active = 1'
    );
    $assignmentLookup->execute(['id' => $assignmentId]);
    $teacherId = $assignmentLookup->fetchColumn();
    if ($teacherId === false) {
        $flash('warning', 'Penugasan tidak ditemukan atau sudah berakhir.');
    }

    $pdo->beginTransaction();
    $teacherLock = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
    $teacherLock->execute(['id' => $teacherId]);
    $assignmentLock = $pdo->prepare(
        'SELECT starts_on
         FROM supervisor_teacher_assignments
         WHERE id = :id AND teacher_id = :teacher_id AND is_active = 1
         FOR UPDATE'
    );
    $assignmentLock->execute([
        'id' => $assignmentId,
        'teacher_id' => $teacherId,
    ]);
    $assignmentStartsOn = $assignmentLock->fetchColumn();
    if ($assignmentStartsOn === false) {
        $pdo->rollBack();
        $flash('warning', 'Penugasan tidak ditemukan atau sudah berakhir.');
    }
    if ($endsOn !== null && $endsOn < $assignmentStartsOn) {
        $pdo->rollBack();
        $flash('danger', 'Tanggal akhir tidak boleh lebih awal dari tanggal mulai penugasan.');
    }

    $overlap = $pdo->prepare(
        "SELECT id
         FROM supervisor_teacher_assignments
         WHERE teacher_id = :teacher_id
           AND id <> :assignment_id
           AND is_active = 1
           AND starts_on <= COALESCE(:ends_on, '9999-12-31')
           AND (ends_on IS NULL OR ends_on >= :starts_on)
         LIMIT 1
         FOR UPDATE"
    );
    $overlap->execute([
        'teacher_id' => $teacherId,
        'assignment_id' => $assignmentId,
        'ends_on' => $endsOn,
        'starts_on' => $assignmentStartsOn,
    ]);
    if ($overlap->fetchColumn() !== false) {
        $pdo->rollBack();
        $flash('warning', 'Periode baru bertumpang tindih dengan penugasan Supervisor lain untuk Guru yang sama.');
    }

    $update = $pdo->prepare(
        'UPDATE supervisor_teacher_assignments
         SET ends_on = :ends_on
         WHERE id = :id AND is_active = 1'
    );
    $update->execute([
        'ends_on' => $endsOn,
        'id' => $assignmentId,
    ]);
    app_write_audit_log(
        $pdo,
        $currentUser,
        'assignment.period_updated',
        'assignment',
        (int) $assignmentId,
        'Tanggal akhir penugasan Supervisor–Guru diperbarui.'
    );
    $pdo->commit();
    $flash('success', 'Periode penugasan berhasil diperbarui.');
}

if ($action === 'deactivate') {
    $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($assignmentId === false || $assignmentId === null) {
        $flash('danger', 'ID penugasan tidak valid.');
    }
    $assignmentLookup = $pdo->prepare(
        'SELECT teacher_id
         FROM supervisor_teacher_assignments
         WHERE id = :id AND is_active = 1'
    );
    $assignmentLookup->execute(['id' => $assignmentId]);
    $teacherId = $assignmentLookup->fetchColumn();
    if ($teacherId === false) {
        $flash('warning', 'Penugasan tidak ditemukan atau sudah berakhir.');
    }
    $pdo->beginTransaction();
    $teacherLock = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
    $teacherLock->execute(['id' => $teacherId]);
    $assignmentLock = $pdo->prepare(
        'SELECT id
         FROM supervisor_teacher_assignments
         WHERE id = :id AND teacher_id = :teacher_id AND is_active = 1
         FOR UPDATE'
    );
    $assignmentLock->execute([
        'id' => $assignmentId,
        'teacher_id' => $teacherId,
    ]);
    if ($assignmentLock->fetchColumn() === false) {
        $pdo->rollBack();
        $flash('warning', 'Penugasan tidak ditemukan atau sudah berakhir.');
    }
    $statement = $pdo->prepare(
        'UPDATE supervisor_teacher_assignments
         SET is_active = 0
         WHERE id = :id AND is_active = 1'
    );
    $statement->execute(['id' => $assignmentId]);
    if ($statement->rowCount() !== 1) {
        $pdo->rollBack();
        $flash('warning', 'Penugasan tidak ditemukan atau sudah berakhir.');
    }
    app_write_audit_log($pdo, $currentUser, 'assignment.deactivated', 'assignment', (int) $assignmentId, 'Penugasan Supervisor–Guru diakhiri.');
    $pdo->commit();
    $flash('success', 'Penugasan berhasil diakhiri.');
}

http_response_code(400);
exit('Aksi penugasan tidak valid.');
