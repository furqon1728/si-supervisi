<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/user_accounts.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$roles = ['admin', 'principal', 'supervisor', 'teacher'];
$action = $_POST['action'] ?? '';
$userId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$flash = static function (string $type, string $message, array $old = [], ?int $editId = null): void {
    $_SESSION['admin_flash'] = [
        'type' => $type,
        'message' => $message,
        'old' => $old,
    ];
    $url = '../public/admin/users.php';
    if ($editId !== null) {
        $url = '../public/admin/user.php?id=' . $editId;
    }
    header('Location: ' . $url);
    exit;
};
$textLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};

if (!in_array($action, ['create', 'update', 'reset_password', 'delete'], true)) {
    http_response_code(400);
    exit('Aksi tidak valid.');
}

if ($action !== 'create' && ($userId === false || $userId === null)) {
    http_response_code(400);
    exit('ID pengguna tidak valid.');
}

if ($action === 'create') {
    $name = $_POST['name'] ?? null;
    $username = $_POST['username'] ?? null;
    $role = $_POST['role'] ?? null;
    $password = $_POST['password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
    $old = [
        'name' => is_string($name) ? trim($name) : '',
        'username' => is_string($username) ? trim($username) : '',
        'role' => is_string($role) ? $role : '',
    ];

    if (!is_string($name) || !is_string($username) || !is_string($role) || !is_string($password) || !is_string($passwordConfirmation)) {
        $flash('danger', 'Data formulir tidak valid.', $old);
    }
    $name = trim($name);
    $username = trim($username);

    if ($name === '' || $textLength($name) > 150) {
        $flash('danger', 'Nama wajib diisi dan maksimal 150 karakter.', $old);
    }
    if (!preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $username)) {
        $flash('danger', 'Username harus 3-80 karakter: huruf, angka, titik, garis bawah, atau tanda hubung.', $old);
    }
    if (!in_array($role, $roles, true)) {
        $flash('danger', 'Tipe akun tidak valid.', $old);
    }
    if (strlen($password) < 12) {
        $flash('danger', 'Password harus memiliki minimal 12 karakter.', $old);
    }
    if ($password !== $passwordConfirmation) {
        $flash('danger', 'Konfirmasi password tidak cocok.', $old);
    }

    $statement = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    $statement->execute(['username' => $username]);
    if ($statement->fetchColumn() !== false) {
        $flash('danger', 'Username tersebut sudah digunakan.', $old);
    }

    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'INSERT INTO users (name, username, password_hash, role)
         VALUES (:name, :username, :password_hash, :role)'
    );
    $statement->execute([
        'name' => $name,
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role' => $role,
    ]);
    $newUserId = (int) $pdo->lastInsertId();
    app_write_audit_log(
        $pdo,
        $currentUser,
        'account.created',
        'user',
        $newUserId,
        'Akun ' . $username . ' dibuat dengan role ' . $role . '.'
    );
    $pdo->commit();

    $flash('success', 'Akun berhasil dibuat.');
}

$userId = (int) $userId;
$statement = $pdo->prepare(
    'SELECT id, username, role, is_active
     FROM users
     WHERE id = :id
     LIMIT 1'
);
$statement->execute(['id' => $userId]);
$targetUser = $statement->fetch(PDO::FETCH_ASSOC);
if ($targetUser === false) {
    http_response_code(404);
    exit('Pengguna tidak ditemukan.');
}

if ($action === 'delete') {
    if (($_POST['confirm_delete'] ?? null) !== '1') {
        $flash('danger', 'Konfirmasi penghapusan belum diberikan.', [], $userId);
    }
    if ($userId === (int) $currentUser['id']) {
        $flash('danger', 'Akun yang sedang digunakan tidak dapat dihapus.', [], $userId);
    }

    $pdo->beginTransaction();
    $targetLock = $pdo->prepare(
        'SELECT id, username, role, is_active FROM users WHERE id = :id FOR UPDATE'
    );
    $targetLock->execute(['id' => $userId]);
    $targetUser = $targetLock->fetch(PDO::FETCH_ASSOC);
    if ($targetUser === false) {
        $pdo->rollBack();
        http_response_code(404);
        exit('Pengguna tidak ditemukan.');
    }

    $activeAdmins = $pdo->query(
        "SELECT id FROM users WHERE role = 'admin' AND is_active = 1 FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (
        $targetUser['role'] === 'admin'
        && (int) $targetUser['is_active'] === 1
        && count($activeAdmins) <= 1
    ) {
        $pdo->rollBack();
        $flash('danger', 'Admin aktif terakhir tidak dapat dihapus.', [], $userId);
    }
    if ($targetUser['role'] === 'principal' && (int) $targetUser['is_active'] === 1) {
        $activePrincipals = $pdo->query(
            "SELECT id FROM users WHERE role = 'principal' AND is_active = 1 FOR UPDATE"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count($activePrincipals) <= 1) {
            $pdo->rollBack();
            $flash('danger', 'Kepala Sekolah aktif terakhir tidak dapat dihapus.', [], $userId);
        }
    }

    $deletionBlockers = app_user_account_deletion_blockers($pdo, $userId);
    if ($deletionBlockers !== []) {
        $pdo->rollBack();
        $flash(
            'danger',
            'Akun tidak dapat dihapus karena ' . implode(', ', $deletionBlockers) . '.',
            [],
            $userId
        );
    }

    try {
        $deleteStatement = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $deleteStatement->execute(['id' => $userId]);
        app_write_audit_log(
            $pdo,
            $currentUser,
            'account.deleted',
            'user',
            $userId,
            'Akun ' . $targetUser['username'] . ' dihapus permanen.'
        );
        $pdo->commit();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception->getCode() === '23000') {
            error_log('Unable to delete linked user account ' . $userId . ': ' . $exception->getMessage());
            $flash('danger', 'Akun tidak dapat dihapus karena sudah memiliki keterkaitan. Data tidak diubah.', [], $userId);
        }
        throw $exception;
    }

    $flash('success', 'Akun berhasil dihapus permanen.');
}

if ($action === 'reset_password') {
    $password = $_POST['password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
    if (!is_string($password) || !is_string($passwordConfirmation)) {
        $flash('danger', 'Data password tidak valid.', [], $userId);
    }
    if (strlen($password) < 12) {
        $flash('danger', 'Password harus memiliki minimal 12 karakter.', [], $userId);
    }
    if ($password !== $passwordConfirmation) {
        $flash('danger', 'Konfirmasi password tidak cocok.', [], $userId);
    }

    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'UPDATE users
         SET password_hash = :password_hash
         WHERE id = :id'
    );
    $statement->execute([
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'id' => $userId,
    ]);
    app_write_audit_log(
        $pdo,
        $currentUser,
        'account.password_reset',
        'user',
        $userId,
        'Password akun ' . $targetUser['username'] . ' direset oleh admin.'
    );
    $pdo->commit();
    $flash('success', 'Password akun berhasil direset.', [], $userId);
}

$name = $_POST['name'] ?? null;
$username = $_POST['username'] ?? null;
$role = $_POST['role'] ?? null;
$isActive = $_POST['is_active'] ?? null;
$old = [
    'name' => is_string($name) ? trim($name) : '',
    'username' => is_string($username) ? trim($username) : '',
    'role' => is_string($role) ? $role : '',
];

if (!is_string($name) || !is_string($username) || !is_string($role) || !in_array($isActive, ['0', '1'], true)) {
    $flash('danger', 'Data formulir tidak valid.', $old, $userId);
}
$name = trim($name);
$username = trim($username);
$isActive = (int) $isActive;

if ($name === '' || $textLength($name) > 150) {
    $flash('danger', 'Nama wajib diisi dan maksimal 150 karakter.', $old, $userId);
}
if (!preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $username)) {
    $flash('danger', 'Username harus 3-80 karakter: huruf, angka, titik, garis bawah, atau tanda hubung.', $old, $userId);
}
if (!in_array($role, $roles, true)) {
    $flash('danger', 'Tipe akun tidak valid.', $old, $userId);
}
$statement = $pdo->prepare(
    'SELECT id FROM users WHERE username = :username AND id <> :id LIMIT 1'
);
$statement->execute([
    'username' => $username,
    'id' => $userId,
]);
if ($statement->fetchColumn() !== false) {
    $flash('danger', 'Username tersebut sudah digunakan.', $old, $userId);
}

$isEditingSelf = $userId === (int) $currentUser['id'];
if ($isEditingSelf && ($role !== 'admin' || $isActive !== 1)) {
    $flash('danger', 'Akun admin yang sedang digunakan tidak dapat diturunkan rolenya atau dinonaktifkan.', $old, $userId);
}

$pdo->beginTransaction();
$targetLock = $pdo->prepare(
    'SELECT role, is_active FROM users WHERE id = :id FOR UPDATE'
);
$targetLock->execute(['id' => $userId]);
$targetUser = $targetLock->fetch(PDO::FETCH_ASSOC);
if ($targetUser === false) {
    $pdo->rollBack();
    http_response_code(404);
    exit('Pengguna tidak ditemukan.');
}
$activeAdmins = $pdo->query(
    "SELECT id FROM users WHERE role = 'admin' AND is_active = 1 FOR UPDATE"
)->fetchAll(PDO::FETCH_COLUMN);
$targetIsActiveAdmin = $targetUser['role'] === 'admin' && (int) $targetUser['is_active'] === 1;
$willRemainActiveAdmin = $role === 'admin' && $isActive === 1;

if ($targetIsActiveAdmin && !$willRemainActiveAdmin && count($activeAdmins) <= 1) {
    $pdo->rollBack();
    $flash('danger', 'Tidak dapat menonaktifkan atau mengubah role admin aktif terakhir.', $old, $userId);
}

if (
    in_array($targetUser['role'], ['supervisor', 'principal'], true)
    && ($role !== $targetUser['role'] || $isActive !== 1)
) {
    $assignmentStatement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM supervisor_teacher_assignments
         WHERE supervisor_user_id = :supervisor_user_id
           AND is_active = 1
           AND (ends_on IS NULL OR ends_on >= CURRENT_DATE())'
    );
    $assignmentStatement->execute(['supervisor_user_id' => $userId]);
    if ((int) $assignmentStatement->fetchColumn() > 0) {
        $pdo->rollBack();
        $flash('danger', 'Tutup atau alihkan penugasan aktif sebelum mengubah role atau menonaktifkan akun penanggung jawab supervisi.', $old, $userId);
    }
}

$targetIsActivePrincipal = $targetUser['role'] === 'principal' && (int) $targetUser['is_active'] === 1;
$willRemainActivePrincipal = $role === 'principal' && $isActive === 1;
if ($targetIsActivePrincipal && !$willRemainActivePrincipal) {
    $activePrincipals = $pdo->query(
        "SELECT id FROM users WHERE role = 'principal' AND is_active = 1 FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (count($activePrincipals) <= 1) {
        $pdo->rollBack();
        $flash('danger', 'Tidak dapat menonaktifkan atau mengubah role Kepala Sekolah aktif terakhir.', $old, $userId);
    }
}

$statement = $pdo->prepare(
    'UPDATE users
     SET name = :name, username = :username, role = :role, is_active = :is_active
     WHERE id = :id'
);
$statement->execute([
    'name' => $name,
    'username' => $username,
    'role' => $role,
    'is_active' => $isActive,
    'id' => $userId,
]);
app_write_audit_log(
    $pdo,
    $currentUser,
    'account.updated',
    'user',
    $userId,
    'Data akun ' . $username . ' dan pengaturan akses diperbarui.'
);
if ($role !== 'teacher') {
    $teacherStatement = $pdo->prepare('UPDATE teachers SET user_id = NULL WHERE user_id = :user_id');
    $teacherStatement->execute(['user_id' => $userId]);
}
$pdo->commit();

$flash('success', 'Akun berhasil diperbarui.', [], $userId);
