<?php
require_once __DIR__ . '/../includes/auth.php';
app_require_roles(['admin', 'principal', 'supervisor', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/school_media.php';

$settingsStatement = $pdo->prepare(
    'SELECT principal_signature_path, principal_signature_consent_at
     FROM school_settings
     WHERE id = 1
     LIMIT 1'
);
$settingsStatement->execute();
$settings = $settingsStatement->fetch(PDO::FETCH_ASSOC);
if (
    $settings === false
    || empty($settings['principal_signature_consent_at'])
    || !is_string($settings['principal_signature_path'])
) {
    http_response_code(404);
    exit('Tanda tangan sekolah tidak ditemukan.');
}

$absolutePath = app_resolve_school_media_path($settings['principal_signature_path']);
if ($absolutePath === false) {
    http_response_code(404);
    exit('Tanda tangan sekolah tidak ditemukan.');
}
$imageInfo = getimagesize($absolutePath);
$mimeType = $imageInfo['mime'] ?? '';
if ($imageInfo === false || !in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
    http_response_code(404);
    exit('Tanda tangan sekolah tidak valid.');
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($absolutePath));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($absolutePath);
