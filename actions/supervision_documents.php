<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/supervision_documents.php';
require_once __DIR__ . '/../includes/teacher_profile.php';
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

if ($currentUser['role'] === 'teacher') {
    app_require_teacher_profile($pdo, $currentUser);
}

$scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$category = $_POST['category'] ?? null;
$policy = app_supervision_document_policy();
if ($scheduleId === false || $scheduleId === null || !is_string($category) || !isset($policy[$category])) {
    http_response_code(400);
    exit('Jadwal atau kategori dokumen tidak valid.');
}
$scheduleId = (int) $scheduleId;
$stage = app_supervision_document_stage($category);
$flash = static function (string $type, string $message) use ($scheduleId, $stage, $currentUser): void {
    $_SESSION['supervision_document_flash'] = [
        'type' => $type,
        'message' => $message,
        'schedule_id' => $scheduleId,
        'stage' => $stage,
    ];
    if ($currentUser['role'] === 'teacher') {
        header('Location: ../public/teacher/supervision-documents.php?schedule_id=' . $scheduleId);
    } else {
        header('Location: ../public/observation.php?schedule_id=' . $scheduleId . '&stage=' . rawurlencode($stage));
    }
    exit;
};

$scheduleStatement = $pdo->prepare(
    "SELECT s.status, s.reviewed_by_user_id, s.teacher_id, t.user_id AS teacher_user_id
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     WHERE s.id = :id
     LIMIT 1"
);
$scheduleStatement->execute(['id' => $scheduleId]);
$schedule = $scheduleStatement->fetch(PDO::FETCH_ASSOC);
if ($schedule === false || !in_array($schedule['status'], ['approved', 'completed'], true)) {
    http_response_code(404);
    exit('Jadwal tidak ditemukan atau belum disetujui.');
}
if (
    app_user_is_supervisory_role($currentUser)
    && !app_supervisor_has_active_teacher_assignment(
        $pdo,
        (int) $currentUser['id'],
        (int) $schedule['teacher_id']
    )
) {
    http_response_code(404);
    exit('Jadwal tidak ditemukan atau bukan tanggung jawab Anda.');
}
$action = $_POST['action'] ?? null;
if ($action === 'review') {
    if (
        !app_user_is_supervisory_role($currentUser)
        || $category !== 'lesson_plan'
    ) {
        http_response_code(403);
        exit('Hanya supervisor penanggung jawab yang dapat menelaah RPP.');
    }

    $documentId = filter_var($_POST['document_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $decision = $_POST['decision'] ?? null;
    $reviewNotes = $_POST['review_notes'] ?? '';
    $reviewNotesLength = is_string($reviewNotes)
        ? (function_exists('mb_strlen') ? mb_strlen($reviewNotes, 'UTF-8') : strlen($reviewNotes))
        : 0;
    if (
        $documentId === false
        || $documentId === null
        || !is_string($decision)
        || !in_array($decision, ['approved', 'revision_requested'], true)
        || !is_string($reviewNotes)
        || $reviewNotesLength > 2000
        || ($decision === 'revision_requested' && trim($reviewNotes) === '')
    ) {
        $flash('danger', 'Keputusan tidak valid. Catatan wajib diisi saat meminta revisi.');
    }

    $pdo->beginTransaction();
    $teacherLock = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
    $teacherLock->execute(['id' => (int) $schedule['teacher_id']]);
    if (!app_supervisor_has_active_teacher_assignment(
        $pdo,
        (int) $currentUser['id'],
        (int) $schedule['teacher_id']
    )) {
        $pdo->rollBack();
        $flash('warning', 'Penugasan guru sudah berakhir. RPP tidak dapat ditelaah.');
    }
    $documentStatement = $pdo->prepare(
        'SELECT id, review_status
         FROM supervision_documents
         WHERE id = :id AND schedule_id = :schedule_id AND category = \'lesson_plan\'
         LIMIT 1
         FOR UPDATE'
    );
    $documentStatement->execute([
        'id' => $documentId,
        'schedule_id' => $scheduleId,
    ]);
    $document = $documentStatement->fetch(PDO::FETCH_ASSOC);
    if ($document === false || $document['review_status'] !== 'pending') {
        $pdo->rollBack();
        $flash('warning', 'RPP tidak ditemukan atau sudah ditelaah.');
    }
    $reviewStatement = $pdo->prepare(
        'UPDATE supervision_documents
         SET review_status = :review_status,
             reviewed_by_user_id = :reviewed_by_user_id,
             review_notes = :review_notes,
             reviewed_at = NOW()
         WHERE id = :id'
    );
    $reviewStatement->execute([
        'review_status' => $decision,
        'reviewed_by_user_id' => $currentUser['id'],
        'review_notes' => trim($reviewNotes) !== '' ? trim($reviewNotes) : null,
        'id' => $documentId,
    ]);
    app_write_audit_log(
        $pdo,
        $currentUser,
        'document.reviewed',
        'document',
        (int) $documentId,
        $decision === 'approved' ? 'RPP disetujui.' : 'RPP diminta untuk direvisi.'
    );
    if ($schedule['teacher_user_id'] !== null) {
        app_create_notification(
            $pdo,
            (int) $schedule['teacher_user_id'],
            $decision === 'approved' ? 'document.approved' : 'document.revision_requested',
            $decision === 'approved' ? 'RPP disetujui' : 'RPP perlu direvisi',
            $decision === 'approved'
                ? 'RPP Anda telah disetujui supervisor.'
                : 'RPP Anda perlu direvisi. Buka dokumen untuk melihat catatan supervisor.',
            'teacher/supervision-documents.php?schedule_id=' . $scheduleId,
            'document',
            (int) $documentId
        );
    }
    $pdo->commit();
    $flash('success', $decision === 'approved' ? 'RPP disetujui.' : 'Permintaan revisi RPP dikirim kepada guru.');
}

if ($currentUser['role'] !== 'teacher' || (int) $schedule['teacher_user_id'] !== (int) $currentUser['id']) {
    if ($action === 'upload' || $action === 'delete') {
        http_response_code(403);
        exit('Hanya guru pemilik jadwal yang dapat mengunggah atau menghapus lampiran.');
    }
}

if ($action === 'delete') {
    $documentId = filter_var($_POST['document_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($documentId === false || $documentId === null) {
        http_response_code(400);
        exit('ID lampiran tidak valid.');
    }

    $pdo->beginTransaction();
    $documentStatement = $pdo->prepare(
        'SELECT id, stored_path, review_status, uploaded_by_user_id
         FROM supervision_documents
         WHERE id = :id AND schedule_id = :schedule_id AND category = :category
         LIMIT 1
         FOR UPDATE'
    );
    $documentStatement->execute([
        'id' => $documentId,
        'schedule_id' => $scheduleId,
        'category' => $category,
    ]);
    $document = $documentStatement->fetch(PDO::FETCH_ASSOC);
    if ($document === false) {
        $pdo->rollBack();
        $flash('danger', 'Lampiran tidak ditemukan.');
    }
    if (
        (int) $document['uploaded_by_user_id'] !== (int) $currentUser['id']
        || ($category === 'lesson_plan' && $document['review_status'] !== 'revision_requested')
    ) {
        $pdo->rollBack();
        $flash('warning', 'Lampiran ini hanya dapat dihapus setelah revisi diminta atau oleh pengunggahnya.');
    }

    $deleteStatement = $pdo->prepare('DELETE FROM supervision_documents WHERE id = :id');
    $deleteStatement->execute(['id' => $documentId]);
    app_write_audit_log(
        $pdo,
        $currentUser,
        'document.deleted',
        'document',
        (int) $documentId,
        'Lampiran supervisi dihapus oleh pengunggah.'
    );
    $pdo->commit();
    app_delete_supervision_document_file((string) $document['stored_path']);
    $flash('success', 'Lampiran berhasil dihapus.');
}

if ($action !== 'upload') {
    http_response_code(400);
    exit('Aksi lampiran tidak valid.');
}
if ($currentUser['role'] !== 'teacher' || (int) $schedule['teacher_user_id'] !== (int) $currentUser['id']) {
    http_response_code(403);
    exit('Hanya guru pemilik jadwal yang dapat mengunggah dokumen.');
}

try {
    $uploads = app_normalize_supervision_uploads($_FILES['files'] ?? []);
} catch (InvalidArgumentException $exception) {
    $flash('danger', $exception->getMessage());
}
if ($uploads === []) {
    $flash('danger', 'Pilih file yang akan diunggah.');
}
if (count($uploads) > $policy[$category]['max_files']) {
    $flash('danger', 'Jumlah file melebihi batas yang diizinkan.');
}

$storedFiles = [];
$removedFiles = [];
$committed = false;
$uploadError = null;
try {
    $pdo->beginTransaction();
    $lockSchedule = $pdo->prepare(
        'SELECT s.status, s.reviewed_by_user_id, t.user_id AS teacher_user_id
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE s.id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $lockSchedule->execute(['id' => $scheduleId]);
    $lockedSchedule = $lockSchedule->fetch(PDO::FETCH_ASSOC);
    if (
        $lockedSchedule === false
        || !in_array($lockedSchedule['status'], ['approved', 'completed'], true)
        || (int) $lockedSchedule['teacher_user_id'] !== (int) $currentUser['id']
    ) {
        $pdo->rollBack();
        $flash('danger', 'Jadwal tidak lagi tersedia untuk mengelola lampiran.');
    }

    $countStatement = $pdo->prepare(
        'SELECT id, stored_path, review_status
         FROM supervision_documents
         WHERE schedule_id = :schedule_id AND category = :category'
    );
    $countStatement->execute([
        'schedule_id' => $scheduleId,
        'category' => $category,
    ]);
    $existingDocuments = $countStatement->fetchAll(PDO::FETCH_ASSOC);
    $isRevisionReplacement = $category === 'lesson_plan'
        && count($existingDocuments) === 1
        && $existingDocuments[0]['review_status'] === 'revision_requested';
    if (
        $category === 'lesson_plan'
        && $existingDocuments !== []
        && !$isRevisionReplacement
    ) {
        $pdo->rollBack();
        $flash('warning', 'RPP sedang menunggu telaah atau sudah disetujui.');
    }
    if (
        $category === 'classroom_photo'
        && count($existingDocuments) + count($uploads) > $policy[$category]['max_files']
    ) {
        $pdo->rollBack();
        $flash('danger', 'Batas lampiran kategori ini sudah tercapai. Hapus lampiran lama sebelum mengunggah pengganti.');
    }

    if ($isRevisionReplacement) {
        $deleteOldStatement = $pdo->prepare('DELETE FROM supervision_documents WHERE id = :id');
        $deleteOldStatement->execute(['id' => $existingDocuments[0]['id']]);
        $removedFiles[] = $existingDocuments[0]['stored_path'];
    }

    $insertStatement = $pdo->prepare(
        'INSERT INTO supervision_documents
            (schedule_id, category, original_name, stored_path, mime_type, file_size, uploaded_by_user_id, review_status)
         VALUES
            (:schedule_id, :category, :original_name, :stored_path, :mime_type, :file_size, :uploaded_by_user_id, :review_status)'
    );
    foreach ($uploads as $upload) {
        $stored = app_store_supervision_document($upload, $scheduleId, $category);
        $storedFiles[] = $stored['stored_path'];
        $insertStatement->execute([
            'schedule_id' => $scheduleId,
            'category' => $category,
            'original_name' => $stored['original_name'],
            'stored_path' => $stored['stored_path'],
            'mime_type' => $stored['mime_type'],
            'file_size' => $stored['file_size'],
            'uploaded_by_user_id' => $currentUser['id'],
            'review_status' => $category === 'lesson_plan' ? 'pending' : 'not_required',
        ]);
    }
    app_write_audit_log(
        $pdo,
        $currentUser,
        'document.uploaded',
        'schedule',
        $scheduleId,
        count($uploads) . ' lampiran kategori ' . $category . ' diunggah.'
    );
    if ($category === 'lesson_plan') {
        foreach (app_get_active_teacher_supervisor_ids($pdo, (int) $schedule['teacher_id']) as $supervisorId) {
            app_create_notification(
                $pdo,
                $supervisorId,
                'document.uploaded',
                'RPP baru menunggu telaah',
                'RPP baru dari ' . $currentUser['name'] . ' menunggu telaah supervisor.',
                'observation.php?schedule_id=' . $scheduleId . '&stage=pre_observation',
                'schedule',
                $scheduleId
            );
        }
    }
    $pdo->commit();
    $committed = true;
} catch (InvalidArgumentException $exception) {
    $uploadError = $exception->getMessage();
} finally {
    if (!$committed) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($storedFiles as $storedPath) {
            app_delete_supervision_document_file($storedPath);
        }
    }
}

if ($uploadError !== null) {
    $flash('danger', $uploadError);
}
if ($committed) {
    foreach ($removedFiles as $storedPath) {
        app_delete_supervision_document_file((string) $storedPath);
    }
}
$flash('success', count($uploads) === 1 ? 'Lampiran berhasil diunggah.' : count($uploads) . ' foto berhasil diunggah.');
