<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/school_media.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$flash = static function (string $type, string $message, array $old = []): void {
    $_SESSION['school_settings_flash'] = [
        'type' => $type,
        'message' => $message,
        'old' => $old,
    ];
    header('Location: ../public/admin/school-settings.php');
    exit;
};
$schoolName = $_POST['school_name'] ?? null;
$principalName = $_POST['principal_name'] ?? null;
$oldValues = [
    'school_name' => is_string($schoolName) ? trim($schoolName) : '',
    'principal_name' => is_string($principalName) ? trim($principalName) : '',
];
$textLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};
if (!is_string($schoolName) || !is_string($principalName)) {
    $flash('danger', 'Data formulir tidak valid.', $oldValues);
}
$schoolName = trim($schoolName);
$principalName = trim($principalName);
if ($schoolName === '' || $textLength($schoolName) > 150) {
    $flash('danger', 'Nama sekolah wajib diisi dan maksimal 150 karakter.', $oldValues);
}
if ($principalName === '' || $textLength($principalName) > 150) {
    $flash('danger', 'Nama kepala sekolah wajib diisi dan maksimal 150 karakter.', $oldValues);
}

$removeSignature = ($_POST['remove_signature'] ?? '') === '1';
$signatureConsent = ($_POST['signature_consent'] ?? '') === '1';
$signatureUpload = $_FILES['principal_signature'] ?? null;
if (
    $signatureUpload !== null
    && (!is_array($signatureUpload) || !isset($signatureUpload['error']) || !is_int($signatureUpload['error']))
) {
    $flash('danger', 'Data unggahan tanda tangan tidak valid.', $oldValues);
}
$hasSignatureUpload = is_array($signatureUpload)
    && $signatureUpload['error'] !== UPLOAD_ERR_NO_FILE;
if ($removeSignature && $hasSignatureUpload) {
    $flash('danger', 'Pilih antara menghapus atau mengganti tanda tangan, bukan keduanya.', $oldValues);
}
if ($hasSignatureUpload && !$signatureConsent) {
    $flash('danger', 'Konfirmasikan bahwa kepala sekolah telah menyetujui penggunaan tanda tangannya.', $oldValues);
}

$newSignaturePath = null;
if ($hasSignatureUpload) {
    try {
        $newSignaturePath = app_store_school_signature_upload($signatureUpload);
    } catch (InvalidArgumentException $exception) {
        $flash('danger', $exception->getMessage(), $oldValues);
    }
}

$committed = false;
$oldSignaturePath = null;
try {
    $pdo->beginTransaction();
    $settingsStatement = $pdo->prepare(
        'SELECT principal_signature_path, principal_signature_consent_at
         FROM school_settings
         WHERE id = 1
         LIMIT 1
         FOR UPDATE'
    );
    $settingsStatement->execute();
    $settings = $settingsStatement->fetch(PDO::FETCH_ASSOC);
    if ($settings === false) {
        throw new RuntimeException('Pengaturan sekolah belum diinisialisasi. Jalankan migrasi database terlebih dahulu.');
    }

    $oldSignaturePath = $settings['principal_signature_path'];
    $signaturePath = $removeSignature
        ? null
        : ($newSignaturePath ?? $oldSignaturePath);
    $consentAt = $removeSignature
        ? null
        : ($hasSignatureUpload
            ? (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s')
            : $settings['principal_signature_consent_at']);

    $updateStatement = $pdo->prepare(
        'UPDATE school_settings
         SET school_name = :school_name,
             principal_name = :principal_name,
             principal_signature_path = :principal_signature_path,
             principal_signature_consent_at = :principal_signature_consent_at,
             updated_by_user_id = :updated_by_user_id
         WHERE id = 1'
    );
    $updateStatement->execute([
        'school_name' => $schoolName,
        'principal_name' => $principalName,
        'principal_signature_path' => $signaturePath,
        'principal_signature_consent_at' => $consentAt,
        'updated_by_user_id' => $currentUser['id'],
    ]);
    app_write_audit_log(
        $pdo,
        $currentUser,
        'school.settings_updated',
        'school_settings',
        1,
        'Data sekolah diperbarui.'
    );
    $pdo->commit();
    $committed = true;
} finally {
    if (!$committed) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_delete_school_media_file($newSignaturePath);
    }
}

if (($removeSignature || $newSignaturePath !== null) && $oldSignaturePath !== null) {
    app_delete_school_media_file((string) $oldSignaturePath);
}

$flash('success', 'Pengaturan sekolah berhasil disimpan.');
