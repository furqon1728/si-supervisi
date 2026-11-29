<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/supervisor_profile.php';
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

app_require_supervisor_signature($pdo, $currentUser);

$scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$stage = $_POST['stage'] ?? null;
$stageKeys = ['pre_observation', 'class_observation', 'follow_up'];
$stages = [
    'pre_observation' => 'Pra-observasi',
    'class_observation' => 'Observasi kelas',
    'follow_up' => 'Tindak lanjut',
];
$flash = static function (string $type, string $message, int $scheduleId, string $stage, array $old = []): void {
    $_SESSION['observation_flash'] = [
        'type' => $type,
        'message' => $message,
        'schedule_id' => $scheduleId,
        'stage' => $stage,
        'old' => $old,
    ];
    header('Location: ../public/observation.php?schedule_id=' . $scheduleId . '&stage=' . rawurlencode($stage));
    exit;
};
$fail = static function (string $message, int $scheduleId, string $stage, array $old = []) use ($pdo, $flash): void {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $flash('danger', $message, $scheduleId, $stage, $old);
};

if ($scheduleId === false || $scheduleId === null || !is_string($stage) || !in_array($stage, $stageKeys, true)) {
    http_response_code(400);
    exit('Jadwal atau tahap observasi tidak valid.');
}
$scheduleId = (int) $scheduleId;
$observedAtValue = $_POST['observed_at'] ?? null;
$notesValue = $_POST['notes'] ?? '';
$recommendationsValue = $_POST['recommendations'] ?? '';
$scores = $_POST['scores'] ?? [];
$scoreNotes = $_POST['score_notes'] ?? [];
$old = [
    'observed_at' => is_string($observedAtValue) ? $observedAtValue : '',
    'notes' => is_string($notesValue) ? $notesValue : '',
    'recommendations' => is_string($recommendationsValue) ? $recommendationsValue : '',
    'scores' => is_array($scores) ? $scores : [],
    'score_notes' => is_array($scoreNotes) ? $scoreNotes : [],
];

if (
    !is_string($observedAtValue)
    || !is_string($notesValue)
    || !is_string($recommendationsValue)
    || !is_array($scores)
    || !is_array($scoreNotes)
) {
    $flash('danger', 'Data formulir tidak valid.', $scheduleId, $stage, $old);
}
$timezone = new DateTimeZone('Asia/Jakarta');
$observedAt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $observedAtValue, $timezone);
$dateErrors = DateTimeImmutable::getLastErrors();
if (
    $observedAt === false
    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
    || $observedAt->format('Y-m-d\TH:i') !== $observedAtValue
    || $observedAt > new DateTimeImmutable('now', $timezone)
) {
    $flash('danger', 'Tanggal dan waktu observasi tidak valid atau berada di masa depan.', $scheduleId, $stage, $old);
}
$observedAtSql = $observedAt->format('Y-m-d H:i:s');
$textLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};
if ($textLength($notesValue) > 20000) {
    $flash('danger', 'Catatan umum maksimal 20000 karakter.', $scheduleId, $stage, $old);
}
if ($textLength($recommendationsValue) > 20000) {
    $flash('danger', 'Rekomendasi maksimal 20000 karakter.', $scheduleId, $stage, $old);
}
if ($stage !== 'follow_up' && trim($recommendationsValue) !== '') {
    $flash('danger', 'Rekomendasi hanya dapat disimpan pada tahap tindak lanjut.', $scheduleId, $stage, $old);
}

$pdo->beginTransaction();
$scheduleStatement = $pdo->prepare(
    'SELECT s.status, s.teacher_id
     FROM schedules s
     WHERE s.id = :id
     FOR UPDATE'
);
$scheduleStatement->execute(['id' => $scheduleId]);
$schedule = $scheduleStatement->fetch(PDO::FETCH_ASSOC);
if ($schedule !== false) {
    $teacherLock = $pdo->prepare('SELECT id FROM teachers WHERE id = :id FOR UPDATE');
    $teacherLock->execute(['id' => (int) $schedule['teacher_id']]);
}
if (
    $schedule === false
    || !in_array($schedule['status'], ['approved', 'completed'], true)
    || !app_supervisor_has_active_teacher_assignment(
        $pdo,
        (int) $currentUser['id'],
        (int) $schedule['teacher_id']
    )
) {
    $fail('Jadwal tidak ditemukan atau belum disetujui untuk observasi.', $scheduleId, $stage, $old);
}
$lessonPlanStatement = $pdo->prepare(
    "SELECT review_status
     FROM supervision_documents
     WHERE schedule_id = :schedule_id AND category = 'lesson_plan'
     ORDER BY id DESC
     LIMIT 1
     FOR UPDATE"
);
$lessonPlanStatement->execute(['schedule_id' => $scheduleId]);
if ($lessonPlanStatement->fetchColumn() !== 'approved') {
    $fail('RPP harus diunggah dan disetujui supervisor sebelum observasi dapat dicatat.', $scheduleId, $stage, $old);
}

$activeIndicators = [];
if ($stage === 'class_observation') {
    $indicatorStatement = $pdo->query(
        'SELECT id, max_score
         FROM indicators
         WHERE is_active = 1
         ORDER BY sort_order ASC, id ASC
         FOR UPDATE'
    );
    $activeIndicators = $indicatorStatement->fetchAll(PDO::FETCH_ASSOC);
    if ($activeIndicators === []) {
        $fail('Belum ada butir instrumen aktif. Aktifkan atau tambahkan butir sebelum mengisi observasi kelas.', $scheduleId, $stage, $old);
    }
} elseif ($scores !== [] || $scoreNotes !== []) {
    $fail('Skor instrumen hanya dapat dikirim pada tahap observasi kelas.', $scheduleId, $stage, $old);
}

$validatedScores = [];
foreach ($activeIndicators as $indicator) {
    $indicatorId = (int) $indicator['id'];
    $scoreValue = $scores[$indicatorId] ?? $scores[(string) $indicatorId] ?? null;
    if (!is_string($scoreValue) || !preg_match('/\A[1-4]\z/', $scoreValue)) {
        $fail('Beri skor 1, 2, 3, atau 4 untuk setiap butir aktif.', $scheduleId, $stage, $old);
    }
    $score = (float) $scoreValue;
    if ($score < 1 || $score > (float) $indicator['max_score'] || (float) $indicator['max_score'] !== 4.0) {
        $fail('Setiap butir instrumen harus menggunakan skala skor 1 sampai 4.', $scheduleId, $stage, $old);
    }

    $indicatorNote = $scoreNotes[$indicatorId] ?? $scoreNotes[(string) $indicatorId] ?? '';
    if (!is_string($indicatorNote) || $textLength($indicatorNote) > 2000) {
        $fail('Catatan setiap indikator maksimal 2000 karakter.', $scheduleId, $stage, $old);
    }
    $validatedScores[] = [
        'indicator_id' => $indicatorId,
        'score' => number_format($score, 2, '.', ''),
        'notes' => trim($indicatorNote) !== '' ? trim($indicatorNote) : null,
    ];
}

$observationStatement = $pdo->prepare(
    'SELECT id
     FROM observations
     WHERE schedule_id = :schedule_id AND stage = :stage
     LIMIT 1
     FOR UPDATE'
);
$observationStatement->execute([
    'schedule_id' => $scheduleId,
    'stage' => $stage,
]);
$observationId = $observationStatement->fetchColumn();
$isNewObservation = $observationId === false;
if ($observationId === false) {
    $observationStatement = $pdo->prepare(
        'INSERT INTO observations
            (schedule_id, stage, observed_at, notes, recommendations, created_by_user_id)
         VALUES
            (:schedule_id, :stage, :observed_at, :notes, :recommendations, :created_by_user_id)'
    );
    $observationStatement->execute([
        'schedule_id' => $scheduleId,
        'stage' => $stage,
        'observed_at' => $observedAtSql,
        'notes' => trim($notesValue) !== '' ? trim($notesValue) : null,
        'recommendations' => trim($recommendationsValue) !== '' ? trim($recommendationsValue) : null,
        'created_by_user_id' => $currentUser['id'],
    ]);
    $observationId = (int) $pdo->lastInsertId();
} else {
    $observationId = (int) $observationId;
    $observationStatement = $pdo->prepare(
        'UPDATE observations
         SET observed_at = :observed_at, notes = :notes, recommendations = :recommendations
         WHERE id = :id'
    );
    $observationStatement->execute([
        'observed_at' => $observedAtSql,
        'notes' => trim($notesValue) !== '' ? trim($notesValue) : null,
        'recommendations' => trim($recommendationsValue) !== '' ? trim($recommendationsValue) : null,
        'id' => $observationId,
    ]);
}

$scoreStatement = $pdo->prepare(
    'INSERT INTO observation_scores (observation_id, indicator_id, score, notes)
     VALUES (:observation_id, :indicator_id, :score, :notes)
     ON DUPLICATE KEY UPDATE score = :updated_score, notes = :updated_notes'
);
foreach ($validatedScores as $score) {
    $scoreStatement->execute([
        'observation_id' => $observationId,
        'indicator_id' => $score['indicator_id'],
        'score' => $score['score'],
        'notes' => $score['notes'],
        'updated_score' => $score['score'],
        'updated_notes' => $score['notes'],
    ]);
}

$stageCountStatement = $pdo->prepare(
    'SELECT COUNT(*) FROM observations WHERE schedule_id = :schedule_id'
);
$stageCountStatement->execute(['schedule_id' => $scheduleId]);
if ((int) $stageCountStatement->fetchColumn() === count($stageKeys)) {
    $completeStatement = $pdo->prepare(
        "UPDATE schedules SET status = 'completed' WHERE id = :id AND status = 'approved'"
    );
    $completeStatement->execute(['id' => $scheduleId]);
}
app_write_audit_log(
    $pdo,
    $currentUser,
    $isNewObservation ? 'observation.created' : 'observation.updated',
    'observation',
    (int) $observationId,
    $stages[$stage] . ' pada jadwal #' . $scheduleId . ' disimpan.'
);
$pdo->commit();

$flash('success', $stages[$stage] . ' berhasil disimpan.', $scheduleId, $stage);
