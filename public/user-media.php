<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['admin', 'principal', 'supervisor', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

$userId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$type = $_GET['type'] ?? null;
if ($userId === false || $userId === null || !is_string($type) || !in_array($type, ['photo', 'signature'], true)) {
    http_response_code(400);
    exit('Permintaan media tidak valid.');
}

$statement = $pdo->prepare(
    'SELECT photo_path, signature_path, role
     FROM users
     WHERE id = :id AND is_active = 1
     LIMIT 1'
);
$statement->execute(['id' => $userId]);
$userMedia = $statement->fetch(PDO::FETCH_ASSOC);
if ($userMedia === false) {
    http_response_code(404);
    exit('Media tidak ditemukan.');
}

$isAuthorized = (int) $currentUser['id'] === (int) $userId
    || $currentUser['role'] === 'admin';
if (!$isAuthorized && app_user_is_supervisory_role($currentUser)) {
    if ($userMedia['role'] === 'teacher') {
        $teacherStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
        );
        $teacherStatement->execute(['user_id' => $userId]);
        $teacherId = $teacherStatement->fetchColumn();
        $isAuthorized = $teacherId !== false
            && app_supervisor_has_active_teacher_assignment(
                $pdo,
                (int) $currentUser['id'],
                (int) $teacherId
            );
    } elseif (in_array($userMedia['role'], ['supervisor', 'principal'], true) && $type === 'signature') {
        $reportStatement = $pdo->prepare(
            "SELECT COUNT(*)
             FROM schedules s
             JOIN teachers t ON t.id = s.teacher_id
             WHERE s.status = 'completed'
               AND s.reviewed_by_user_id = :reviewer_id
               AND " . app_supervisor_teacher_scope_sql('t', 'assignment_supervisor_id')
        );
        $reportStatement->execute([
            'reviewer_id' => $userId,
            'assignment_supervisor_id' => (int) $currentUser['id'],
        ]);
        $isAuthorized = (int) $reportStatement->fetchColumn() > 0;
    }
}
if (!$isAuthorized && $currentUser['role'] === 'teacher' && $type === 'signature') {
    $teacherStatement = $pdo->prepare(
        'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
    );
    $teacherStatement->execute(['user_id' => $currentUser['id']]);
    $teacherId = $teacherStatement->fetchColumn();
    if ($teacherId !== false) {
        $reportStatement = $pdo->prepare(
            "SELECT COUNT(*)
             FROM schedules
             WHERE teacher_id = :teacher_id
               AND status = 'completed'
               AND reviewed_by_user_id = :reviewer_id"
        );
        $reportStatement->execute([
            'teacher_id' => $teacherId,
            'reviewer_id' => $userId,
        ]);
        $isAuthorized = (int) $reportStatement->fetchColumn() > 0;
    }
}
if (!$isAuthorized) {
    http_response_code(404);
    exit('Media tidak ditemukan.');
}

$relativePath = $userMedia[$type . '_path'];
if (!is_string($relativePath) || strpos($relativePath, 'storage/user-media/') !== 0) {
    http_response_code(404);
    exit('Media tidak ditemukan.');
}
$storageRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'user-media');
$absolutePath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
if ($storageRoot === false || $absolutePath === false || strpos($absolutePath, $storageRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($absolutePath)) {
    http_response_code(404);
    exit('Media tidak ditemukan.');
}

$imageInfo = getimagesize($absolutePath);
$allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
if ($imageInfo === false || !in_array($imageInfo['mime'] ?? '', $allowedTypes, true)) {
    http_response_code(404);
    exit('Media tidak valid.');
}

header('Content-Type: ' . $imageInfo['mime']);
header('Content-Length: ' . (string) filesize($absolutePath));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($absolutePath);
