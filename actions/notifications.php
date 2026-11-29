<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';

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
if ($action === 'mark_all_read') {
    $statement = $pdo->prepare(
        'UPDATE notifications
         SET read_at = NOW()
         WHERE user_id = :user_id AND read_at IS NULL'
    );
    $statement->execute(['user_id' => $currentUser['id']]);
    header('Location: ../public/notifications.php');
    exit;
}

$notificationId = filter_var(
    $_POST['notification_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($notificationId === false || $notificationId === null) {
    http_response_code(400);
    exit('ID notifikasi tidak valid.');
}
if (!in_array($action, ['open', 'mark_read'], true)) {
    http_response_code(400);
    exit('Aksi notifikasi tidak valid.');
}

$notificationStatement = $pdo->prepare(
    'SELECT target_path
     FROM notifications
     WHERE id = :id AND user_id = :user_id
     LIMIT 1'
);
$notificationStatement->execute([
    'id' => $notificationId,
    'user_id' => $currentUser['id'],
]);
$targetPath = $notificationStatement->fetchColumn();
if ($targetPath === false) {
    http_response_code(404);
    exit('Notifikasi tidak ditemukan.');
}
if (!app_notification_target_path_is_valid((string) $targetPath)) {
    http_response_code(500);
    exit('Tujuan notifikasi tidak valid.');
}

$updateStatement = $pdo->prepare(
    'UPDATE notifications
     SET read_at = COALESCE(read_at, NOW())
     WHERE id = :id AND user_id = :user_id'
);
$updateStatement->execute([
    'id' => $notificationId,
    'user_id' => $currentUser['id'],
]);

if ($action === 'open') {
    header('Location: ../public/' . $targetPath);
    exit;
}
if ($action === 'mark_read') {
    header('Location: ../public/notifications.php');
    exit;
}
