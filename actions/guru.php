<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/teacher_identity.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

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
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$values = [];
foreach (['name', 'identity_type', 'employee_number', 'subject', 'email', 'phone', 'user_id'] as $field) {
    $value = $_POST[$field] ?? '';
    $values[$field] = is_string($value) ? trim($value) : '';
}

$flash = static function (string $type, string $message, array $old = [], ?int $editId = null): void {
    $_SESSION['guru_flash'] = [
        'type' => $type,
        'message' => $message,
        'old' => $old,
        'edit_id' => $editId,
    ];
    $url = '../public/guru.php';
    if ($editId !== null) {
        $url .= '?edit=' . $editId;
    }
    header('Location: ' . $url);
    exit;
};

if (!in_array($action, ['create', 'update'], true)) {
    http_response_code(400);
    exit('Aksi tidak valid.');
}

if ($action === 'create' && $currentUser['role'] !== 'supervisor') {
    http_response_code(403);
    exit('Profil Guru baru hanya dapat ditambahkan oleh akun Supervisor.');
}

if ($action === 'update' && ($id === false || $id === null)) {
    http_response_code(400);
    exit('ID guru tidak valid.');
}

$editId = $action === 'update' ? (int) $id : null;
$name = $values['name'];
$identityType = app_normalize_teacher_identity_type($values['identity_type']);
$employeeNumber = $values['employee_number'] !== '' ? $values['employee_number'] : null;
$subject = $values['subject'] !== '' ? $values['subject'] : null;
$email = $values['email'] !== '' ? $values['email'] : null;
$phone = $values['phone'] !== '' ? $values['phone'] : null;

$length = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};

if ($name === '' || $length($name) > 150) {
    $flash('danger', 'Nama wajib diisi dan maksimal 150 karakter.', $values, $editId);
}
$identityError = app_validate_teacher_identity($values['identity_type'], $values['employee_number']);
if ($identityError !== null) {
    $flash('danger', $identityError, $values, $editId);
}
if ($subject !== null && $length($subject) > 150) {
    $flash('danger', 'Mata pelajaran maksimal 150 karakter.', $values, $editId);
}
if ($email !== null && ($length($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
    $flash('danger', 'Alamat email tidak valid atau terlalu panjang.', $values, $editId);
}
if ($phone !== null && $length($phone) > 30) {
    $flash('danger', 'Nomor telepon maksimal 30 karakter.', $values, $editId);
}

$accountId = null;
if ($action === 'update' && $values['user_id'] !== '') {
    $accountId = filter_var($values['user_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($accountId === false || $accountId === null) {
        $flash('danger', 'Akun guru yang dipilih tidak valid.', $values, $editId);
    }
    $accountId = (int) $accountId;
}

if ($editId === null) {
    $duplicateStatement = $pdo->prepare(
        'SELECT id
         FROM teachers
         WHERE employee_number = :employee_number
         LIMIT 1'
    );
    $duplicateStatement->execute([
        'employee_number' => $employeeNumber,
    ]);
} else {
    $duplicateStatement = $pdo->prepare(
        'SELECT id
         FROM teachers
         WHERE employee_number = :employee_number
           AND id <> :current_id
         LIMIT 1'
    );
    $duplicateStatement->execute([
        'employee_number' => $employeeNumber,
        'current_id' => $editId,
    ]);
}

if ($duplicateStatement->fetchColumn() !== false) {
    $flash('danger', 'Nomor identitas tersebut sudah digunakan Guru lain.', $values, $editId);
}

if ($action === 'create') {
    $pdo->beginTransaction();
    $supervisorLock = $pdo->prepare(
        "SELECT id
         FROM users
         WHERE id = :id AND role = 'supervisor' AND is_active = 1
         FOR UPDATE"
    );
    $supervisorLock->execute(['id' => (int) $currentUser['id']]);
    if ($supervisorLock->fetchColumn() === false) {
        $pdo->rollBack();
        http_response_code(403);
        exit('Akun Supervisor tidak aktif.');
    }
    $statement = $pdo->prepare(
        'INSERT INTO teachers (name, identity_type, employee_number, subject, email, phone)
         VALUES (:name, :identity_type, :employee_number, :subject, :email, :phone)'
    );
    $statement->execute([
        'name' => $name,
        'identity_type' => $identityType,
        'employee_number' => $employeeNumber,
        'subject' => $subject,
        'email' => $email,
        'phone' => $phone,
    ]);
    $teacherId = (int) $pdo->lastInsertId();
    app_write_audit_log(
        $pdo,
        $currentUser,
        'teacher.created',
        'teacher',
        $teacherId,
        'Data guru baru ditambahkan.'
    );
    $pdo->commit();

    $flash('success', 'Profil guru berhasil ditambahkan. Kepala Sekolah perlu menetapkan Supervisor sebelum profil ini dapat diakses.');
}

$pdo->beginTransaction();
$teacherStatement = $pdo->prepare(
    'SELECT id
     FROM teachers
     WHERE id = :id
       AND ' . app_supervisor_teacher_scope_sql('teachers', 'edit_supervisor_id') . '
     FOR UPDATE'
);
$teacherStatement->execute([
    'id' => $editId,
    'edit_supervisor_id' => (int) $currentUser['id'],
]);
if ($teacherStatement->fetchColumn() === false) {
    $pdo->rollBack();
    http_response_code(404);
    exit('Data guru tidak ditemukan.');
}

if ($accountId !== null) {
    $accountStatement = $pdo->prepare(
        "SELECT u.id, u.is_active, linked_teacher.id AS linked_teacher_id
         FROM users u
         LEFT JOIN teachers linked_teacher
           ON linked_teacher.user_id = u.id AND linked_teacher.id = :teacher_id
         WHERE u.id = :user_id AND u.role = 'teacher'
         FOR UPDATE"
    );
    $accountStatement->execute([
        'teacher_id' => $editId,
        'user_id' => $accountId,
    ]);
    $account = $accountStatement->fetch(PDO::FETCH_ASSOC);
    if (
        $account === false
        || ((int) $account['is_active'] !== 1 && $account['linked_teacher_id'] === null)
    ) {
        $pdo->rollBack();
        $flash('danger', 'Akun yang dipilih bukan akun guru aktif.', $values, $editId);
    }

    $linkedStatement = $pdo->prepare(
        'SELECT id FROM teachers WHERE user_id = :user_id AND id <> :id LIMIT 1'
    );
    $linkedStatement->execute([
        'user_id' => $accountId,
        'id' => $editId,
    ]);
    if ($linkedStatement->fetchColumn() !== false) {
        $pdo->rollBack();
        $flash('danger', 'Akun guru tersebut sudah ditautkan ke data guru lain.', $values, $editId);
    }
}

$statement = $pdo->prepare(
    'UPDATE teachers
     SET user_id = :user_id,
         name = :name,
         identity_type = :identity_type,
         employee_number = :employee_number,
         subject = :subject,
         email = :email,
         phone = :phone
     WHERE id = :id'
);
$statement->execute([
    'user_id' => $accountId,
    'name' => $name,
    'identity_type' => $identityType,
    'employee_number' => $employeeNumber,
    'subject' => $subject,
    'email' => $email,
    'phone' => $phone,
    'id' => $editId,
]);
app_write_audit_log(
    $pdo,
    $currentUser,
    'teacher.updated',
    'teacher',
    $editId,
    'Data guru dan tautan akun diperbarui.'
);
if ($accountId !== null) {
    $accountNameStatement = $pdo->prepare(
        'UPDATE users SET name = :name WHERE id = :user_id AND role = \'teacher\''
    );
    $accountNameStatement->execute([
        'name' => $name,
        'user_id' => $accountId,
    ]);
}
$pdo->commit();

$flash('success', 'Data guru berhasil diperbarui.');
