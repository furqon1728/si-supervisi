<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['admin', 'principal', 'supervisor', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/teacher_identity.php';
require_once __DIR__ . '/../includes/user_media.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$isTeacher = $currentUser['role'] === 'teacher';
$values = [];
foreach (['name', 'email', 'phone', 'identity_type', 'employee_number', 'subject'] as $field) {
    $value = $_POST[$field] ?? '';
    if (!is_string($value)) {
        $_SESSION['profile_flash'] = [
            'type' => 'danger',
            'message' => 'Data formulir tidak valid.',
        ];
        header('Location: ../public/profile.php');
        exit;
    }
    $values[$field] = trim($value);
}

$textLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};
$identityError = $isTeacher
    ? app_validate_teacher_identity($values['identity_type'], $values['employee_number'])
    : null;
$error = '';
if ($values['name'] === '' || $textLength($values['name']) > 150) {
    $error = 'Nama wajib diisi dan maksimal 150 karakter.';
} elseif ($isTeacher && $values['email'] === '') {
    $error = 'Email wajib diisi untuk melengkapi profil guru.';
} elseif ($isTeacher && $values['phone'] === '') {
    $error = 'Nomor telepon wajib diisi untuk melengkapi profil guru.';
} elseif ($isTeacher && $identityError !== null) {
    $error = $identityError;
} elseif ($isTeacher && $values['subject'] === '') {
    $error = 'Mata pelajaran wajib diisi untuk melengkapi profil guru.';
} elseif ($values['email'] !== '' && ($textLength($values['email']) > 254 || filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false)) {
    $error = 'Alamat email tidak valid atau terlalu panjang.';
} elseif ($values['phone'] !== '' && $textLength($values['phone']) > 30) {
    $error = 'Nomor telepon maksimal 30 karakter.';
} elseif ($isTeacher && $textLength($values['subject']) > 150) {
    $error = 'Mata pelajaran maksimal 150 karakter.';
}

$removePhoto = ($_POST['remove_photo'] ?? '') === '1';
$removeSignature = ($_POST['remove_signature'] ?? '') === '1';
$signatureConsent = ($_POST['signature_consent'] ?? '') === '1';
$photoUpload = $_FILES['photo'] ?? null;
$signatureUpload = $_FILES['signature'] ?? null;
$hasPhotoUpload = is_array($photoUpload) && ($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
$hasSignatureUpload = is_array($signatureUpload) && ($signatureUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

if ($error === '' && $removePhoto && $hasPhotoUpload) {
    $error = 'Pilih antara menghapus atau mengganti foto, bukan keduanya.';
} elseif (
    $error === ''
    && !in_array($currentUser['role'], ['supervisor', 'principal', 'teacher'], true)
    && ($removeSignature || $hasSignatureUpload)
) {
    $error = 'Role akun ini tidak mengelola tanda tangan melalui profil.';
} elseif ($error === '' && $removeSignature && $hasSignatureUpload) {
    $error = 'Pilih antara menghapus atau mengganti tanda tangan, bukan keduanya.';
} elseif ($error === '' && $hasSignatureUpload && !$signatureConsent) {
    $error = 'Centang persetujuan penggunaan tanda tangan pada laporan sebelum mengunggahnya.';
}

if ($error !== '') {
    $_SESSION['profile_flash'] = [
        'type' => 'danger',
        'message' => $error,
        'old' => $values,
    ];
    header('Location: ../public/profile.php');
    exit;
}

$newMedia = [];
$uploadsCompleted = false;
try {
    try {
        if ($hasPhotoUpload) {
            $newMedia['photo_path'] = app_store_user_media_upload($photoUpload, (int) $currentUser['id'], 'photo', 3 * 1024 * 1024);
        }
        if ($hasSignatureUpload) {
            $newMedia['signature_path'] = app_store_user_media_upload($signatureUpload, (int) $currentUser['id'], 'signature', 2 * 1024 * 1024);
        }
        $uploadsCompleted = true;
    } finally {
        if (!$uploadsCompleted) {
            foreach ($newMedia as $path) {
                app_delete_user_media($path);
            }
        }
    }
} catch (InvalidArgumentException $exception) {
    $_SESSION['profile_flash'] = [
        'type' => 'danger',
        'message' => $exception->getMessage(),
        'old' => $values,
    ];
    header('Location: ../public/profile.php');
    exit;
}

$oldMedia = [];
$pdo->beginTransaction();
try {
    $userStatement = $pdo->prepare(
        'SELECT photo_path, signature_path, signature_consent_at
         FROM users
         WHERE id = :id AND is_active = 1
         LIMIT 1
         FOR UPDATE'
    );
    $userStatement->execute(['id' => $currentUser['id']]);
    $oldUser = $userStatement->fetch(PDO::FETCH_ASSOC);
    if ($oldUser === false) {
        throw new RuntimeException('Akun tidak ditemukan atau sudah dinonaktifkan.');
    }

    $photoPath = $removePhoto ? null : ($newMedia['photo_path'] ?? $oldUser['photo_path']);
    $signaturePath = $removeSignature ? null : ($newMedia['signature_path'] ?? $oldUser['signature_path']);
    $signatureConsentAt = $removeSignature
        ? null
        : ($hasSignatureUpload
            ? (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s')
            : $oldUser['signature_consent_at']);

    if ($photoPath !== $oldUser['photo_path']) {
        $oldMedia[] = $oldUser['photo_path'];
    }
    if ($signaturePath !== $oldUser['signature_path']) {
        $oldMedia[] = $oldUser['signature_path'];
    }

    $updateUser = $pdo->prepare(
        'UPDATE users
         SET name = :name,
             email = :email,
             phone = :phone,
             photo_path = :photo_path,
             signature_path = :signature_path,
             signature_consent_at = :signature_consent_at
         WHERE id = :id'
    );
    $updateUser->execute([
        'name' => $values['name'],
        'email' => $values['email'] !== '' ? $values['email'] : null,
        'phone' => $values['phone'] !== '' ? $values['phone'] : null,
        'photo_path' => $photoPath,
        'signature_path' => $signaturePath,
        'signature_consent_at' => $signatureConsentAt,
        'id' => $currentUser['id'],
    ]);

    if ($isTeacher) {
        $teacherStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1 FOR UPDATE'
        );
        $teacherStatement->execute(['user_id' => $currentUser['id']]);
        $teacherId = $teacherStatement->fetchColumn();
        $identityType = app_normalize_teacher_identity_type($values['identity_type']);
        $employeeNumber = $values['employee_number'] !== '' ? $values['employee_number'] : null;

        if ($teacherId === false) {
            $duplicateStatement = $pdo->prepare(
                'SELECT id FROM teachers
                 WHERE employee_number = :employee_number
                 LIMIT 1
                 FOR UPDATE'
            );
            $duplicateStatement->execute([
                'employee_number' => $employeeNumber,
            ]);
        } else {
            $duplicateStatement = $pdo->prepare(
                'SELECT id FROM teachers
                 WHERE employee_number = :employee_number
                   AND id <> :teacher_id
                 LIMIT 1
                 FOR UPDATE'
            );
            $duplicateStatement->execute([
                'employee_number' => $employeeNumber,
                'teacher_id' => (int) $teacherId,
            ]);
        }
        if ($duplicateStatement->fetchColumn() !== false) {
            throw new InvalidArgumentException('Nomor identitas tersebut sudah digunakan Guru lain.');
        }

        if ($teacherId === false) {
            $saveTeacher = $pdo->prepare(
                'INSERT INTO teachers (user_id, name, identity_type, employee_number, subject, email, phone)
                 VALUES (:user_id, :name, :identity_type, :employee_number, :subject, :email, :phone)'
            );
        } else {
            $saveTeacher = $pdo->prepare(
                'UPDATE teachers
                 SET name = :name,
                     identity_type = :identity_type,
                     employee_number = :employee_number,
                     subject = :subject,
                     email = :email,
                     phone = :phone
                 WHERE id = :id AND user_id = :user_id'
            );
            $saveTeacher->bindValue(':id', (int) $teacherId, PDO::PARAM_INT);
        }
        $saveTeacher->bindValue(':user_id', (int) $currentUser['id'], PDO::PARAM_INT);
        $saveTeacher->bindValue(':name', $values['name'], PDO::PARAM_STR);
        $saveTeacher->bindValue(':identity_type', $identityType, PDO::PARAM_STR);
        $saveTeacher->bindValue(':employee_number', $employeeNumber, $employeeNumber === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $saveTeacher->bindValue(':subject', $values['subject'] !== '' ? $values['subject'] : null, $values['subject'] === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $saveTeacher->bindValue(':email', $values['email'] !== '' ? $values['email'] : null, $values['email'] === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $saveTeacher->bindValue(':phone', $values['phone'] !== '' ? $values['phone'] : null, $values['phone'] === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $saveTeacher->execute();
    }

    app_write_audit_log(
        $pdo,
        $currentUser,
        'profile.updated',
        'profile',
        (int) $currentUser['id'],
        'Profil pengguna diperbarui.'
    );
    $pdo->commit();
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($newMedia as $path) {
        app_delete_user_media($path);
    }
    $_SESSION['profile_flash'] = [
        'type' => 'danger',
        'message' => $exception->getMessage(),
        'old' => $values,
    ];
    header('Location: ../public/profile.php');
    exit;
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($newMedia as $path) {
        app_delete_user_media($path);
    }
    throw $exception;
}

foreach ($oldMedia as $path) {
    app_delete_user_media($path);
}

$_SESSION['profile_flash'] = [
    'type' => 'success',
    'message' => 'Profil berhasil diperbarui.',
];
header('Location: ../public/profile.php');
exit;
