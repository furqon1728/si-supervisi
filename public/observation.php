<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/supervision_documents.php';
require_once __DIR__ . '/../includes/supervisor_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

app_require_supervisor_signature($pdo, $currentUser);

$scheduleId = filter_var($_GET['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($scheduleId === false || $scheduleId === null) {
    http_response_code(400);
    exit('ID jadwal tidak valid.');
}

$scheduleStatement = $pdo->prepare(
    'SELECT s.id, s.scheduled_at, s.status, s.reviewed_by_user_id,
            s.class_name, s.academic_year, s.semester,
            t.name AS teacher_name, t.subject
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     WHERE s.id = :id
       AND s.status IN (\'approved\', \'completed\')
       AND ' . app_supervisor_teacher_scope_sql('t', 'observation_supervisor_id') . '
     LIMIT 1'
);
$scheduleStatement->execute([
    'id' => $scheduleId,
    'observation_supervisor_id' => (int) $currentUser['id'],
]);
$schedule = $scheduleStatement->fetch(PDO::FETCH_ASSOC);
if ($schedule === false) {
    http_response_code(404);
    exit('Jadwal tidak ditemukan atau belum disetujui.');
}

$documentPolicy = app_supervision_document_policy();
$canManageDocuments = true;
$documentsByCategory = [
    'lesson_plan' => [],
    'classroom_photo' => [],
];
$lessonPlanApproved = false;
if ($canManageDocuments) {
    $documentStatement = $pdo->prepare(
        'SELECT id, category, original_name, mime_type, file_size, created_at,
                review_status, review_notes
         FROM supervision_documents
         WHERE schedule_id = :schedule_id
         ORDER BY created_at ASC, id ASC'
    );
    $documentStatement->execute(['schedule_id' => $scheduleId]);
    foreach ($documentStatement->fetchAll(PDO::FETCH_ASSOC) as $document) {
        $documentsByCategory[$document['category']][] = $document;
    }
    $lessonPlanApproved = isset($documentsByCategory['lesson_plan'][0])
        && $documentsByCategory['lesson_plan'][0]['review_status'] === 'approved';
}

$stages = [
    'pre_observation' => 'Pra-observasi',
    'class_observation' => 'Observasi kelas',
    'follow_up' => 'Tindak lanjut',
];
$observationStatement = $pdo->prepare(
    'SELECT id, stage, observed_at, notes, recommendations
     FROM observations
     WHERE schedule_id = :schedule_id'
);
$observationStatement->execute(['schedule_id' => $scheduleId]);
$observationsByStage = [];
foreach ($observationStatement->fetchAll(PDO::FETCH_ASSOC) as $observation) {
    $observationsByStage[$observation['stage']] = $observation;
}

$stage = $_GET['stage'] ?? null;
if ($stage === null) {
    $stage = 'pre_observation';
    foreach ($stages as $stageKey => $label) {
        if (!isset($observationsByStage[$stageKey])) {
            $stage = $stageKey;
            break;
        }
    }
}
if (!is_string($stage) || !array_key_exists($stage, $stages)) {
    http_response_code(400);
    exit('Tahap observasi tidak valid.');
}

$selectedObservation = $observationsByStage[$stage] ?? null;
$flash = $_SESSION['observation_flash'] ?? null;
unset($_SESSION['observation_flash']);
$documentFlash = $_SESSION['supervision_document_flash'] ?? null;
unset($_SESSION['supervision_document_flash']);
$identityFlash = $_SESSION['schedule_identity_flash'] ?? null;
unset($_SESSION['schedule_identity_flash']);
$isCurrentIdentityFlash = is_array($identityFlash)
    && (int) ($identityFlash['schedule_id'] ?? 0) === $scheduleId;
$oldValues = is_array($flash['old'] ?? null) ? $flash['old'] : [];
$isCurrentFlash = is_array($flash) && (int) ($flash['schedule_id'] ?? 0) === $scheduleId && ($flash['stage'] ?? '') === $stage;
$isCurrentDocumentFlash = is_array($documentFlash)
    && (int) ($documentFlash['schedule_id'] ?? 0) === $scheduleId
    && ($documentFlash['stage'] ?? '') === $stage;
$scoreValues = is_array($oldValues['scores'] ?? null) ? $oldValues['scores'] : [];
$scoreNotes = is_array($oldValues['score_notes'] ?? null) ? $oldValues['score_notes'] : [];
$appTimezone = new DateTimeZone('Asia/Jakarta');
$defaultObservedAt = $selectedObservation !== null
    ? (new DateTimeImmutable($selectedObservation['observed_at'], $appTimezone))->format('Y-m-d\TH:i')
    : (new DateTimeImmutable('now', $appTimezone))->format('Y-m-d\TH:i');

$indicators = [];
if ($stage === 'class_observation') {
    $indicatorStatement = $pdo->prepare(
        'SELECT i.id, i.code, i.name, i.description, i.max_score, i.is_active,
                os.score, os.notes AS score_notes
         FROM indicators i
         LEFT JOIN observation_scores os
           ON os.indicator_id = i.id AND os.observation_id = :observation_id
         WHERE i.is_active = 1 OR os.id IS NOT NULL
         ORDER BY i.sort_order ASC, i.id ASC'
    );
    $indicatorStatement->execute([
        'observation_id' => $selectedObservation['id'] ?? 0,
    ]);
    $indicators = $indicatorStatement->fetchAll(PDO::FETCH_ASSOC);
}
$activeIndicatorCount = count(array_filter(
    $indicators,
    static function (array $indicator): bool {
        return (int) $indicator['is_active'] === 1;
    }
));
$selectedScoreCount = 0;
foreach ($indicators as $indicator) {
    if ((int) $indicator['is_active'] !== 1) {
        continue;
    }

    $indicatorId = (int) $indicator['id'];
    $postedScore = $scoreValues[$indicatorId] ?? null;
    $scoreValue = is_string($postedScore)
        ? $postedScore
        : ($indicator['score'] === null ? '' : (string) (int) round((float) $indicator['score']));
    if (in_array($scoreValue, ['1', '2', '3', '4'], true)) {
        $selectedScoreCount++;
    }
}
$scoreProgressPercentage = $activeIndicatorCount > 0
    ? (int) round(($selectedScoreCount / $activeIndicatorCount) * 100)
    : 0;
$indicatorGroupNavigation = [];
foreach ($indicators as $indicator) {
    $group = substr((string) $indicator['code'], 0, 2);
    $groupKey = $group === 'A-' ? 'a' : ($group === 'B-' ? 'b' : 'archive');
    $groupLabel = $group === 'A-'
        ? 'A. Pra Pembelajaran'
        : ($group === 'B-' ? 'B. Kegiatan Inti' : 'Indikator Arsip');
    $indicatorGroupNavigation[$groupKey] = $groupLabel;
}
$successfulObservationSave = $isCurrentFlash && ($flash['type'] ?? '') === 'success';
$failedObservationSave = $isCurrentFlash && ($flash['type'] ?? '') !== 'success';
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($stages[$stage]) ?> | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="assets/css/style.css?v=observation-draft-mobile-20261128">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p>Sistem Informasi<br>Supervisi Pendidikan</p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li class="active"><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                <?php if ($currentUser['role'] === 'supervisor'): ?>
                    <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                <?php endif; ?>
                <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan</a></li>
                <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <li><a href="change-password.php"><i class="fas fa-key"></i>Ubah Kata Sandi</a></li>
                <hr>
                <li>
                    <form method="post" action="logout.php">
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <button type="submit"><i class="fas fa-right-from-bracket"></i>Keluar</button>
                    </form>
                </li>
            </ul>
        </aside>

        <main class="content">
            <div class="topbar">
                <div>
                    <h1 class="h4 mb-0"><?= $escape($stages[$stage]) ?></h1>
                    <span class="text-muted">
                        <?= $escape($schedule['teacher_name']) ?> · <?= $escape($schedule['subject'] ?? 'Mata pelajaran belum diisi') ?>
                        <?php if (!empty($schedule['class_name'])): ?> · Kelas <?= $escape($schedule['class_name']) ?><?php endif; ?>
                        <?php if (!empty($schedule['academic_year'])): ?> · <?= $escape($schedule['academic_year']) ?><?php endif; ?>
                        · <?= $escape($schedule['scheduled_at']) ?>
                    </span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $currentUser['role'] === 'principal' ? 'Kepala Sekolah · Supervisor' : 'Supervisor' ?></span></div>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4">
                <?php foreach ($stages as $stageKey => $label): ?>
                    <?php $stageDone = isset($observationsByStage[$stageKey]); ?>
                    <a
                        class="btn <?= $stageKey === $stage ? 'btn-success' : 'btn-outline-success' ?>"
                        href="observation.php?schedule_id=<?= (int) $scheduleId ?>&amp;stage=<?= rawurlencode($stageKey) ?>"
                    >
                        <?= $escape($label) ?><?= $stageDone ? ' (tersimpan)' : '' ?>
                    </a>
                <?php endforeach; ?>
                <a class="btn btn-outline-secondary ms-auto" href="observations.php">Kembali ke daftar observasi</a>
            </div>

            <?php if ($isCurrentIdentityFlash && isset($identityFlash['message'], $identityFlash['type'])): ?>
                <div class="alert alert-<?= $escape($identityFlash['type']) ?> mt-4" role="status"><?= $escape($identityFlash['message']) ?></div>
            <?php endif; ?>

            <?php if ($canManageDocuments): ?>
                <section class="panel-card mt-4">
                    <h2 class="h5 mb-2">Identitas Supervisi</h2>
                    <p class="text-muted">Lengkapi kelas dan tahun ajaran agar tercantum pada laporan akhir.</p>
                    <form method="post" action="../actions/schedules.php">
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <input type="hidden" name="action" value="update_identity">
                        <input type="hidden" name="schedule_id" value="<?= (int) $scheduleId ?>">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="class_name">Kelas yang disupervisi</label>
                                <input class="form-control" id="class_name" name="class_name" maxlength="50" value="<?= $escape($schedule['class_name'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="academic_year">Tahun ajaran</label>
                                <input class="form-control" id="academic_year" name="academic_year" maxlength="9" pattern="[0-9]{4}/[0-9]{4}" value="<?= $escape($schedule['academic_year'] ?? '') ?>" placeholder="2026/2027" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="semester">Semester</label>
                                <select class="form-select" id="semester" name="semester" required>
                                    <option value="">Pilih semester</option>
                                    <option value="Ganjil" <?= ($schedule['semester'] ?? '') === 'Ganjil' ? 'selected' : '' ?>>Ganjil</option>
                                    <option value="Genap" <?= ($schedule['semester'] ?? '') === 'Genap' ? 'selected' : '' ?>>Genap</option>
                                </select>
                            </div>
                        </div>
                        <button class="btn btn-outline-success mt-3" type="submit">Simpan Identitas</button>
                    </form>
                </section>
            <?php endif; ?>

            <?php if ($isCurrentFlash && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>
            <?php if ($isCurrentDocumentFlash && isset($documentFlash['message'], $documentFlash['type'])): ?>
                <div class="alert alert-<?= $escape($documentFlash['type']) ?> mt-4" role="status"><?= $escape($documentFlash['message']) ?></div>
            <?php endif; ?>

            <?php if ($stage === 'pre_observation' || $stage === 'class_observation'): ?>
                <?php
                $documentCategory = $stage === 'pre_observation' ? 'lesson_plan' : 'classroom_photo';
                $documentLabel = $documentPolicy[$documentCategory]['label'];
                $currentDocuments = $documentsByCategory[$documentCategory];
                ?>
                <section class="panel-card mt-4">
                    <h2 class="h5 mb-2"><?= $escape($documentLabel) ?></h2>
                    <?php if ($documentCategory === 'lesson_plan'): ?>
                        <p class="text-muted">Tinjau RPP / Modul Ajar yang diunggah guru sebelum memulai observasi.</p>
                    <?php else: ?>
                        <p class="text-muted">Dokumentasi yang diunggah guru. Gunakan hanya sesuai izin dan kebijakan privasi sekolah.</p>
                    <?php endif; ?>

                    <?php if ($currentDocuments !== []): ?>
                        <div class="row g-3">
                            <?php foreach ($currentDocuments as $document): ?>
                                <div class="<?= $documentCategory === 'classroom_photo' ? 'col-sm-6 col-lg-4' : 'col-12' ?>">
                                    <div class="border rounded p-3 h-100">
                                        <?php if ($documentCategory === 'classroom_photo'): ?>
                                            <img
                                                class="img-fluid rounded border mb-2"
                                                src="supervision-document.php?id=<?= (int) $document['id'] ?>"
                                                alt="Foto pembelajaran: <?= $escape($document['original_name']) ?>"
                                                style="max-height: 180px"
                                            >
                                        <?php else: ?>
                                            <?php
                                            $reviewLabels = [
                                                'pending' => ['Menunggu telaah', 'warning'],
                                                'approved' => ['Disetujui', 'success'],
                                                'revision_requested' => ['Perlu direvisi', 'danger'],
                                                'not_required' => ['Belum ditelaah', 'secondary'],
                                            ];
                                            [$reviewLabel, $reviewColor] = $reviewLabels[$document['review_status']] ?? ['Status tidak diketahui', 'secondary'];
                                            ?>
                                            <span class="badge text-bg-<?= $escape($reviewColor) ?> mb-2"><?= $escape($reviewLabel) ?></span>
                                            <?php if (!empty($document['review_notes'])): ?>
                                                <div class="alert alert-info py-2"><?= nl2br($escape($document['review_notes'])) ?></div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <div class="fw-semibold text-break"><?= $escape($document['original_name']) ?></div>
                                        <div class="small text-muted mb-2">
                                            <?= number_format((int) $document['file_size'] / (1024 * 1024), 2, ',', '.') ?> MB
                                            · <?= $escape($document['created_at']) ?>
                                        </div>
                                        <div class="d-flex flex-wrap gap-2">
                                            <?php if ($document['mime_type'] === 'application/pdf'): ?>
                                                <a class="btn btn-sm btn-outline-primary" href="supervision-document.php?id=<?= (int) $document['id'] ?>&amp;view=1" target="_blank" rel="noopener">
                                                    <i class="fas fa-eye me-1" aria-hidden="true"></i>Pratinjau PDF
                                                </a>
                                            <?php endif; ?>
                                            <a class="btn btn-sm btn-outline-success" href="supervision-document.php?id=<?= (int) $document['id'] ?>&amp;download=1">
                                                <i class="fas fa-download me-1" aria-hidden="true"></i>Unduh
                                            </a>
                                        </div>
                                        <?php if ($documentCategory === 'lesson_plan' && $document['review_status'] === 'pending'): ?>
                                            <form class="border-top mt-3 pt-3" method="post" action="../actions/supervision_documents.php">
                                                <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                                <input type="hidden" name="schedule_id" value="<?= (int) $scheduleId ?>">
                                                <input type="hidden" name="category" value="lesson_plan">
                                                <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                                                <input type="hidden" name="action" value="review">
                                                <label class="form-label" for="review_notes">Catatan telaah / revisi</label>
                                                <textarea class="form-control mb-2" id="review_notes" name="review_notes" rows="3" maxlength="2000" placeholder="Wajib diisi jika meminta revisi"></textarea>
                                                <button class="btn btn-sm btn-success" name="decision" value="approved" type="submit">Setujui RPP</button>
                                                <button class="btn btn-sm btn-outline-danger" name="decision" value="revision_requested" type="submit">
                                                    Minta Revisi
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning mb-0" role="status">Guru belum mengunggah <?= $escape($documentLabel) ?>.</div>
                    <?php endif; ?>
                    <?php if ($documentCategory === 'lesson_plan' && $currentDocuments !== [] && $currentDocuments[0]['review_status'] !== 'approved'): ?>
                        <div class="alert alert-info mt-3 mb-0" role="note">
                            Setujui RPP sebelum mengisi pra-observasi atau observasi kelas.
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="panel-card mt-4">
                <h2 class="h5 mb-2"><?= $escape($stages[$stage]) ?></h2>
                <p class="text-muted">
                    <?= $selectedObservation === null ? 'Belum ada catatan untuk tahap ini.' : 'Tahap ini sudah tersimpan dan dapat diperbarui.' ?>
                    <?php if ($stage === 'class_observation'): ?>
                        Beri skor 1–4 pada setiap butir instrumen. Pra-observasi dan tindak lanjut hanya berisi catatan.
                    <?php else: ?>
                        Tahap ini hanya menyimpan waktu dan catatan; penilaian angka dilakukan pada observasi kelas.
                    <?php endif; ?>
                </p>

                <?php if (!$lessonPlanApproved): ?>
                    <div class="alert alert-warning mt-4" role="status">
                        <?= $documentsByCategory['lesson_plan'] === []
                            ? 'Guru belum mengunggah RPP. Observasi belum dapat dicatat.'
                            : 'RPP belum disetujui. Tinjau dokumen di atas sebelum melanjutkan observasi.' ?>
                    </div>
                <?php elseif ($stage === 'class_observation' && $activeIndicatorCount === 0): ?>
                    <div class="alert alert-warning" role="alert">
                        Belum ada butir instrumen aktif. Aktifkan atau tambahkan butir sebelum mengisi observasi kelas.
                        <?php if ($currentUser['role'] === 'supervisor'): ?>
                            <a href="indicators.php">Kelola indikator</a>.
                        <?php else: ?>
                            Hubungi Supervisor untuk mengelola indikator.
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <form
                        id="observation-form"
                        method="post"
                        action="../actions/observations.php"
                        data-draft-key="si-supervisi-observation-<?= (int) $currentUser['id'] ?>-<?= (int) $scheduleId ?>-<?= $escape($stage) ?>"
                        data-draft-clear="<?= $successfulObservationSave ? 'true' : 'false' ?>"
                        data-draft-server-priority="<?= $failedObservationSave ? 'true' : 'false' ?>"
                        data-stage-completed="<?= $selectedObservation !== null ? 'true' : 'false' ?>"
                    >
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <input type="hidden" name="schedule_id" value="<?= (int) $scheduleId ?>">
                        <input type="hidden" name="stage" value="<?= $escape($stage) ?>">
                        <p class="form-text mb-3" id="draft-status" role="status" aria-live="polite">
                            Draft disimpan sementara di tab browser ini; klik tombol simpan untuk mengirimnya ke server.
                        </p>

                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label" for="observed_at">Tanggal dan waktu observasi</label>
                                <input class="form-control" type="datetime-local" id="observed_at" name="observed_at" value="<?= $escape($oldValues['observed_at'] ?? $defaultObservedAt) ?>" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="notes">Catatan umum</label>
                                <textarea class="form-control" id="notes" name="notes" rows="4" maxlength="20000"><?= $escape($oldValues['notes'] ?? ($selectedObservation['notes'] ?? '')) ?></textarea>
                            </div>
                            <?php if ($stage === 'follow_up'): ?>
                                <div class="col-12">
                                    <label class="form-label" for="recommendations">Rekomendasi supervisor</label>
                                    <textarea class="form-control" id="recommendations" name="recommendations" rows="4" maxlength="20000"><?= $escape($oldValues['recommendations'] ?? ($selectedObservation['recommendations'] ?? '')) ?></textarea>
                                    <div class="form-text">Catat saran perbaikan atau tindak lanjut yang disepakati.</div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($stage === 'class_observation'): ?>
                            <h3 class="h6 mt-4">Skor Instrumen Observasi Kelas</h3>
                            <?php if ($indicatorGroupNavigation !== []): ?>
                                <nav class="indicator-group-nav mb-3" aria-label="Pindah ke kelompok indikator">
                                    <?php foreach ($indicatorGroupNavigation as $groupKey => $groupLabel): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="#indicator-group-<?= $escape($groupKey) ?>"><?= $escape($groupLabel) ?></a>
                                    <?php endforeach; ?>
                                </nav>
                            <?php endif; ?>
                            <div class="observation-score-progress mb-3">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <span class="small text-muted">Progres pengisian skor</span>
                                    <strong class="small" id="score-progress-status" role="status" aria-live="polite">
                                        <?= $selectedScoreCount ?> dari <?= $activeIndicatorCount ?> indikator diberi skor
                                    </strong>
                                </div>
                                <div
                                    class="progress"
                                    role="progressbar"
                                    aria-label="Progres pengisian skor"
                                    aria-valuemin="0"
                                    aria-valuemax="<?= $activeIndicatorCount ?>"
                                    aria-valuenow="<?= $selectedScoreCount ?>"
                                >
                                    <div
                                        class="progress-bar"
                                        id="score-progress-bar"
                                        style="width: <?= $scoreProgressPercentage ?>%"
                                    ></div>
                                </div>
                                <div class="form-text mt-2">Pilih satu nilai untuk setiap butir aktif. Catatan tiap butir bersifat opsional.</div>
                            </div>
                            <div class="row g-3">
                                <?php $previousGroup = null; ?>
                                <?php foreach ($indicators as $indicator): ?>
                                    <?php
                                    $indicatorId = (int) $indicator['id'];
                                    $isActive = (int) $indicator['is_active'] === 1;
                                    $group = substr((string) $indicator['code'], 0, 2);
                                    $groupKey = $group === 'A-' ? 'a' : ($group === 'B-' ? 'b' : 'archive');
                                    $groupLabel = $group === 'A-' ? 'A. Pra Pembelajaran' : ($group === 'B-' ? 'B. Kegiatan Inti' : 'Indikator Arsip');
                                    $scaleLabel = $isActive
                                        ? 'Skala 1–4'
                                        : 'Arsip · maksimum ' . number_format((float) $indicator['max_score'], 0, ',', '.');
                                    $postedScore = $scoreValues[$indicatorId] ?? null;
                                    $scoreValue = is_string($postedScore)
                                        ? $postedScore
                                        : ($indicator['score'] === null ? '' : (string) (int) round((float) $indicator['score']));
                                    $postedScoreNote = $scoreNotes[$indicatorId] ?? null;
                                    $scoreNoteValue = is_string($postedScoreNote)
                                        ? $postedScoreNote
                                        : (is_string($indicator['score_notes']) ? $indicator['score_notes'] : '');
                                    ?>
                                    <?php if ($group !== $previousGroup): ?>
                                        <div class="col-12">
                                            <h4 class="h6 mb-0 mt-2" id="indicator-group-<?= $escape($groupKey) ?>"><?= $escape($groupLabel) ?></h4>
                                        </div>
                                        <?php $previousGroup = $group; ?>
                                    <?php endif; ?>
                                    <div class="col-12">
                                        <div class="observation-indicator border rounded p-3">
                                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                                <h5 class="form-label fw-semibold mb-1" id="indicator_<?= $indicatorId ?>">
                                                    <?= $escape($indicator['name']) ?>
                                                </h5>
                                                <span class="small text-muted"><?= $escape($indicator['code']) ?> · <?= $escape($scaleLabel) ?></span>
                                            </div>
                                            <?php if (!empty($indicator['description'])): ?>
                                                <p class="small text-muted mb-2"><?= $escape($indicator['description']) ?></p>
                                            <?php endif; ?>
                                            <?php if ($isActive): ?>
                                                <fieldset class="score-selector mb-3" aria-labelledby="indicator_<?= $indicatorId ?>">
                                                    <legend class="visually-hidden">Pilih skor untuk <?= $escape($indicator['name']) ?></legend>
                                                    <div class="score-options">
                                                        <?php foreach ([4 => 'Sangat Baik', 3 => 'Baik', 2 => 'Cukup', 1 => 'Kurang'] as $scoreOption => $scoreLabel): ?>
                                                            <label class="score-option" data-score="<?= $scoreOption ?>">
                                                                <input
                                                                    class="score-option-input"
                                                                    type="radio"
                                                                    name="scores[<?= $indicatorId ?>]"
                                                                    value="<?= $scoreOption ?>"
                                                                    <?= $scoreValue === (string) $scoreOption ? 'checked' : '' ?>
                                                                    required
                                                                >
                                                                <span class="score-option-label">
                                                                    <span class="score-option-number"><?= $scoreOption ?></span>
                                                                    <span class="score-option-text"><?= $escape($scoreLabel) ?></span>
                                                                    <span class="score-option-check" aria-hidden="true">✓</span>
                                                                </span>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </fieldset>
                                                <label class="form-label small mb-1" for="score_note_<?= $indicatorId ?>">Catatan butir (opsional)</label>
                                                <textarea
                                                    class="form-control"
                                                    id="score_note_<?= $indicatorId ?>"
                                                    name="score_notes[<?= $indicatorId ?>]"
                                                    rows="2"
                                                    maxlength="2000"
                                                    placeholder="Tambahkan catatan khusus untuk indikator ini"
                                                ><?= $escape($scoreNoteValue) ?></textarea>
                                            <?php else: ?>
                                                <p class="mb-0 small text-muted">
                                                    Butir arsip nonaktif; skor tersimpan <?= $escape($indicator['score']) ?> dipertahankan untuk riwayat.
                                                </p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <button class="btn btn-success mt-4" type="submit">Simpan Tahap Observasi</button>
                    </form>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script src="assets/js/observation.js?v=observation-draft-mobile-20261128" defer></script>
</body>
</html>
