<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/audit_log.php';
require_once __DIR__ . '/../../includes/backup.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}
if (($_POST['confirm_backup'] ?? null) !== '1') {
    http_response_code(400);
    exit('Konfirmasi backup wajib diberikan.');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$archivePath = null;
try {
    $archivePath = app_create_backup_archive(
        $pdo,
        dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
    );
    app_write_audit_log(
        $pdo,
        $currentUser,
        'backup.created',
        'backup',
        null,
        'Backup database dan berkas storage berhasil dibuat.'
    );
    $archiveSize = filesize($archivePath);
    if ($archiveSize === false) {
        throw new RuntimeException('Ukuran arsip backup tidak dapat dibaca.');
    }
} catch (Throwable $exception) {
    if (is_string($archivePath) && is_file($archivePath)) {
        app_backup_remove_temp_file($archivePath);
    }
    error_log('Unable to create SI-SUPERVISI backup: ' . $exception->getMessage());
    http_response_code(500);
    exit('Backup gagal dibuat. Periksa log server atau hubungi administrator sistem.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
register_shutdown_function(static function () use ($archivePath): void {
    app_backup_remove_temp_file($archivePath);
});
header('Content-Type: application/gzip');
header('Content-Disposition: attachment; filename="si-supervisi-backup-' . gmdate('Ymd-His') . '.tar.gz"');
header('Content-Length: ' . $archiveSize);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
try {
    if (@readfile($archivePath) === false) {
        error_log('Unable to stream SI-SUPERVISI backup archive.');
    }
} finally {
    app_backup_remove_temp_file($archivePath);
}
