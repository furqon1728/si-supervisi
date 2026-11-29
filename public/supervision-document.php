<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/supervision_documents.php';
require_once __DIR__ . '/../includes/teacher_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

if ($currentUser['role'] === 'teacher') {
    app_require_teacher_profile($pdo, $currentUser);
}

$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($documentId === false || $documentId === null) {
    http_response_code(404);
    exit('Lampiran tidak ditemukan.');
}

$statement = $pdo->prepare(
    "SELECT d.original_name, d.stored_path, d.mime_type, d.file_size,
            s.reviewed_by_user_id, s.status, s.teacher_id, t.user_id AS teacher_user_id
     FROM supervision_documents d
     JOIN schedules s ON s.id = d.schedule_id
     JOIN teachers t ON t.id = s.teacher_id
     WHERE d.id = :id AND s.status IN ('approved', 'completed')
     LIMIT 1"
);
$statement->execute(['id' => $documentId]);
$document = $statement->fetch(PDO::FETCH_ASSOC);
if ($document === false) {
    http_response_code(404);
    exit('Lampiran tidak ditemukan.');
}

$isAuthorized = (app_user_is_supervisory_role($currentUser)
        && app_supervisor_has_active_teacher_assignment(
            $pdo,
            (int) $currentUser['id'],
            (int) $document['teacher_id']
        ))
    || ($currentUser['role'] === 'teacher'
        && (int) $document['teacher_user_id'] === (int) $currentUser['id']);
if (!$isAuthorized) {
    http_response_code(404);
    exit('Lampiran tidak ditemukan.');
}

$allowedTypes = [
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'image/jpeg',
    'image/png',
    'image/webp',
];
if (!in_array($document['mime_type'], $allowedTypes, true)) {
    http_response_code(404);
    exit('Tipe lampiran tidak valid.');
}
$absolutePath = app_resolve_supervision_document_path((string) $document['stored_path']);
if ($absolutePath === false || (int) filesize($absolutePath) !== (int) $document['file_size']) {
    http_response_code(404);
    exit('Lampiran tidak ditemukan.');
}

$isDownload = ($_GET['download'] ?? '') === '1';
$isPdfPreview = $document['mime_type'] === 'application/pdf'
    && ($_GET['view'] ?? '') === '1'
    && !$isDownload;
$inline = !$isDownload && (strpos($document['mime_type'], 'image/') === 0 || $isPdfPreview);
$disposition = $inline ? 'inline' : 'attachment';
$extensionsByMime = [
    'application/pdf' => 'pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];
$originalName = str_replace(["\r", "\n"], '', (string) $document['original_name']);
header('Content-Type: ' . $document['mime_type']);
header('Content-Length: ' . (string) filesize($absolutePath));
header(
    'Content-Disposition: ' . $disposition
    . '; filename="lampiran-' . (int) $documentId . '.' . $extensionsByMime[$document['mime_type']] . '"'
    . '; filename*=UTF-8\'\'' . rawurlencode($originalName)
);
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($absolutePath);
