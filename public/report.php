<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/school_media.php';
require_once __DIR__ . '/../includes/teacher_profile.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

$isSupervisor = app_user_is_supervisory_role($currentUser);
$isPdfDownload = ($_GET['download'] ?? '') === 'pdf';
$teacherId = null;
if (!$isSupervisor) {
    app_require_teacher_profile($pdo, $currentUser);
    $teacherStatement = $pdo->prepare(
        'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
    );
    $teacherStatement->execute(['user_id' => $currentUser['id']]);
    $teacherId = $teacherStatement->fetchColumn();
    if ($teacherId === false) {
        header('Location: profile.php?setup=1');
        exit;
    }
}

$scheduleId = filter_var($_GET['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($scheduleId === false || $scheduleId === null) {
    http_response_code(400);
    exit('ID jadwal tidak valid.');
}

$scheduleQuery =
    "SELECT s.id, s.class_name, s.academic_year, s.semester, s.scheduled_at, s.reviewed_by_user_id,
            t.name AS teacher_name, t.subject, t.user_id AS teacher_user_id,
            teacher_user.signature_path AS teacher_signature_path,
            teacher_user.signature_consent_at AS teacher_signature_consent_at,
            reviewer.name AS reviewer_name,
            reviewer.signature_path AS reviewer_signature_path,
            reviewer.signature_consent_at AS reviewer_signature_consent_at
     FROM schedules s
     JOIN teachers t ON t.id = s.teacher_id
     LEFT JOIN users teacher_user ON teacher_user.id = t.user_id
     LEFT JOIN users reviewer ON reviewer.id = s.reviewed_by_user_id
     WHERE s.id = :id AND s.status = 'completed'";
$scheduleParams = ['id' => $scheduleId];
if ($isSupervisor) {
    $scheduleQuery .= ' AND ' . app_supervisor_teacher_scope_sql('t', 'report_supervisor_id');
    $scheduleParams['report_supervisor_id'] = (int) $currentUser['id'];
} else {
    $scheduleQuery .= ' AND t.id = :teacher_id';
    $scheduleParams['teacher_id'] = $teacherId;
}
$scheduleStatement = $pdo->prepare($scheduleQuery . ' LIMIT 1');
$scheduleStatement->execute($scheduleParams);
$schedule = $scheduleStatement->fetch(PDO::FETCH_ASSOC);
if ($schedule === false) {
    http_response_code(404);
    exit('Laporan tidak ditemukan atau supervisi belum selesai.');
}

$schoolSettingsStatement = $pdo->query(
    'SELECT school_name, principal_name, principal_signature_path, principal_signature_consent_at,
            updated_by_user_id
     FROM school_settings
     WHERE id = 1
     LIMIT 1'
);
$schoolSettings = $schoolSettingsStatement->fetch(PDO::FETCH_ASSOC) ?: [];
$principalName = !empty($schoolSettings['updated_by_user_id'])
    ? trim((string) ($schoolSettings['principal_name'] ?? ''))
    : '';
$hasPrincipalSignatory = $principalName !== '';
$schoolSignatureSource = null;
$principalAccountSignaturePath = null;
if (
    $hasPrincipalSignatory
    && !empty($schoolSettings['principal_signature_path'])
    && !empty($schoolSettings['principal_signature_consent_at'])
) {
    $schoolSignaturePath = app_resolve_school_media_path((string) $schoolSettings['principal_signature_path']);
    if ($schoolSignaturePath === false) {
        http_response_code(500);
        exit('Berkas tanda tangan kepala sekolah yang disetujui tidak ditemukan.');
    }
    $schoolSignatureImage = getimagesize($schoolSignaturePath);
    $schoolSignatureMime = $schoolSignatureImage['mime'] ?? '';
    if ($schoolSignatureImage === false || !in_array($schoolSignatureMime, ['image/jpeg', 'image/png'], true)) {
        http_response_code(500);
        exit('Berkas tanda tangan kepala sekolah bukan gambar yang valid.');
    }
    if ($isPdfDownload) {
        $schoolSignatureContents = file_get_contents($schoolSignaturePath);
        if ($schoolSignatureContents === false) {
            http_response_code(500);
            exit('Gambar tanda tangan kepala sekolah tidak dapat dibaca untuk PDF.');
        }
        $schoolSignatureSource = 'data:' . $schoolSignatureMime . ';base64,' . base64_encode($schoolSignatureContents);
    } else {
        $schoolSignatureSource = 'school-media.php';
    }
}
if ($schoolSignatureSource === null && $hasPrincipalSignatory) {
    $principalSignatureStatement = $pdo->prepare(
        'SELECT signature_path
         FROM users
         WHERE name = :name
           AND role IN (\'supervisor\', \'principal\', \'teacher\')
           AND is_active = 1
           AND signature_path IS NOT NULL
           AND signature_path <> \'\'
           AND signature_consent_at IS NOT NULL
         LIMIT 2'
    );
    $principalSignatureStatement->execute(['name' => $principalName]);
    $principalSignaturePaths = $principalSignatureStatement->fetchAll(PDO::FETCH_COLUMN);
    if (count($principalSignaturePaths) === 1 && is_string($principalSignaturePaths[0])) {
        $principalSignaturePath = $principalSignaturePaths[0];
        $principalAccountSignaturePath = $principalSignaturePath;
    }
}

$stages = [
    'pre_observation' => 'Pra-observasi',
    'class_observation' => 'Observasi kelas',
    'follow_up' => 'Tindak lanjut',
];
$observationStatement = $pdo->prepare(
    'SELECT o.id, o.stage, o.observed_at, o.notes, o.recommendations, u.name AS observer_name
     FROM observations o
     LEFT JOIN users u ON u.id = o.created_by_user_id
     WHERE o.schedule_id = :schedule_id'
);
$observationStatement->execute(['schedule_id' => $scheduleId]);
$observationsByStage = [];
foreach ($observationStatement->fetchAll(PDO::FETCH_ASSOC) as $observation) {
    $observationsByStage[$observation['stage']] = [
        'id' => (int) $observation['id'],
        'observed_at' => $observation['observed_at'],
        'notes' => $observation['notes'],
        'recommendations' => $observation['recommendations'],
        'observer_name' => $observation['observer_name'],
        'scores' => [],
        'average' => null,
    ];
}
if (count($observationsByStage) !== count($stages)) {
    http_response_code(409);
    exit('Laporan belum lengkap. Pastikan ketiga tahap observasi tersimpan.');
}

$scoreStatement = $pdo->prepare(
    'SELECT o.stage, i.id AS indicator_id, i.code, i.name, i.max_score,
            os.score, os.notes AS score_notes
     FROM observations o
     LEFT JOIN observation_scores os ON os.observation_id = o.id
     LEFT JOIN indicators i ON i.id = os.indicator_id
     WHERE o.schedule_id = :schedule_id
     ORDER BY
        CASE o.stage
            WHEN \'pre_observation\' THEN 1
            WHEN \'class_observation\' THEN 2
            WHEN \'follow_up\' THEN 3
            ELSE 4
        END,
        i.sort_order ASC, i.id ASC'
);
$scoreStatement->execute(['schedule_id' => $scheduleId]);
$rubricTotalScore = 0.0;
$rubricMaximumScore = 0.0;
$rubricScoreCount = 0;
foreach ($scoreStatement->fetchAll(PDO::FETCH_ASSOC) as $score) {
    if ($score['indicator_id'] === null) {
        continue;
    }

    $scoreValue = (float) $score['score'];
    $maxScore = (float) $score['max_score'];
    $attainment = $maxScore > 0 ? ($scoreValue / $maxScore) * 100 : null;
    $isDraftRubricItem = preg_match('/\A(?:A-[123][a-e]|B-[4-7][a-e])\z/', (string) $score['code']) === 1;
    $observationsByStage[$score['stage']]['scores'][] = [
        'code' => $score['code'],
        'name' => $score['name'],
        'max_score' => $maxScore,
        'score' => $scoreValue,
        'notes' => $score['score_notes'],
        'attainment' => $attainment,
    ];
    if ($score['stage'] === 'class_observation' && $isDraftRubricItem) {
        $rubricTotalScore += $scoreValue;
        $rubricMaximumScore += $maxScore;
        $rubricScoreCount++;
    }
}

foreach ($observationsByStage as &$observation) {
    $stageAttainments = array_filter(
        array_map(
            static function (array $score): ?float {
                return $score['attainment'];
            },
            $observation['scores']
        ),
        static function (?float $attainment): bool {
            return $attainment !== null;
        }
    );
    if ($stageAttainments !== []) {
        $observation['average'] = array_sum($stageAttainments) / count($stageAttainments);
    }
}
unset($observation);

$rubricIsComplete = $rubricScoreCount === 35 && abs($rubricMaximumScore - 140.0) < 0.001;
$rubricScore = $rubricIsComplete && $rubricMaximumScore > 0
    ? ($rubricTotalScore / $rubricMaximumScore) * 100
    : null;
$roundedRubricScore = $rubricScore !== null
    ? (int) round($rubricScore, 0, PHP_ROUND_HALF_UP)
    : null;
$rubricCategory = $roundedRubricScore === null
    ? null
    : ($roundedRubricScore >= 91 ? 'Amat Baik' : ($roundedRubricScore >= 81 ? 'Baik' : ($roundedRubricScore >= 71 ? 'Cukup' : 'Kurang')));
$teacherSignatureUserId = !empty($schedule['teacher_signature_path']) && !empty($schedule['teacher_signature_consent_at'])
    ? (int) $schedule['teacher_user_id']
    : null;
$supervisorSignatureUserId = !empty($schedule['reviewer_signature_path']) && !empty($schedule['reviewer_signature_consent_at'])
    ? (int) $schedule['reviewed_by_user_id']
    : null;
$canViewSupervisionDocuments = $isSupervisor
    ? (int) $schedule['reviewed_by_user_id'] === (int) $currentUser['id']
    : (int) $schedule['teacher_user_id'] === (int) $currentUser['id'];
$documentsByCategory = [
    'lesson_plan' => [],
    'classroom_photo' => [],
];
if ($canViewSupervisionDocuments) {
    $documentStatement = $pdo->prepare(
        'SELECT id, category, original_name, mime_type, file_size, created_at
         FROM supervision_documents
         WHERE schedule_id = :schedule_id
         ORDER BY category ASC, created_at ASC, id ASC'
    );
    $documentStatement->execute(['schedule_id' => $scheduleId]);
    foreach ($documentStatement->fetchAll(PDO::FETCH_ASSOC) as $document) {
        $documentsByCategory[$document['category']][] = $document;
    }
}
if ($isPdfDownload) {
    $autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoloadPath)) {
        http_response_code(500);
        exit('Pustaka PDF belum terpasang di server.');
    }
    require_once $autoloadPath;
}
$signatureDataUri = static function (string $relativePath): string {
    $expectedPrefix = 'storage/user-media/';
    if (strpos($relativePath, $expectedPrefix) !== 0) {
        http_response_code(500);
        exit('Jalur tanda tangan laporan tidak valid.');
    }

    $projectRoot = dirname(__DIR__);
    $storageRoot = realpath($projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'user-media');
    $absolutePath = realpath($projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if (
        $storageRoot === false
        || $absolutePath === false
        || strpos($absolutePath, $storageRoot . DIRECTORY_SEPARATOR) !== 0
        || !is_file($absolutePath)
    ) {
        http_response_code(500);
        exit('Berkas tanda tangan yang disetujui tidak ditemukan.');
    }

    $imageInfo = getimagesize($absolutePath);
    $mimeType = $imageInfo['mime'] ?? '';
    if ($imageInfo === false || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(500);
        exit('Berkas tanda tangan laporan bukan gambar yang valid.');
    }

    if ($mimeType === 'image/webp') {
        if (!function_exists('imagecreatefromwebp')) {
            http_response_code(500);
            exit('Ekstensi GD dengan dukungan WebP diperlukan untuk memasukkan tanda tangan ini ke PDF.');
        }
        $image = imagecreatefromwebp($absolutePath);
        if ($image === false) {
            http_response_code(500);
            exit('Gambar tanda tangan WebP tidak dapat diproses.');
        }
        ob_start();
        $pngCreated = imagepng($image);
        $imageContents = ob_get_clean();
        imagedestroy($image);
        if (!$pngCreated || !is_string($imageContents)) {
            http_response_code(500);
            exit('Gambar tanda tangan tidak dapat disiapkan untuk PDF.');
        }
        $mimeType = 'image/png';
    } else {
        $imageContents = file_get_contents($absolutePath);
        if ($imageContents === false) {
            http_response_code(500);
            exit('Gambar tanda tangan tidak dapat dibaca untuk PDF.');
        }
    }

    return 'data:' . $mimeType . ';base64,' . base64_encode($imageContents);
};
if ($schoolSignatureSource === null && $principalAccountSignaturePath !== null) {
    $schoolSignatureSource = $signatureDataUri($principalAccountSignaturePath);
}
$teacherSignatureSource = $teacherSignatureUserId === null
    ? null
    : ($isPdfDownload
        ? $signatureDataUri((string) $schedule['teacher_signature_path'])
        : 'user-media.php?user_id=' . $teacherSignatureUserId . '&type=signature');
$supervisorSignatureSource = $supervisorSignatureUserId === null
    ? null
    : ($isPdfDownload
        ? $signatureDataUri((string) $schedule['reviewer_signature_path'])
        : 'user-media.php?user_id=' . $supervisorSignatureUserId . '&type=signature');
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDate = static function (string $value): string {
    return (new DateTimeImmutable($value, new DateTimeZone('Asia/Jakarta')))->format('d-m-Y H:i');
};
$printedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d-m-Y H:i');
$teacherSlug = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $schedule['teacher_name']), '-');
$downloadFilename = 'laporan-supervisi-' . ($teacherSlug !== '' ? $teacherSlug : 'guru') . '-' . substr((string) $schedule['scheduled_at'], 0, 10) . '.pdf';
if (($_GET['layout'] ?? '') !== 'legacy') {
    require __DIR__ . '/report-instrument.php';
    exit;
}
ob_start();
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laporan Supervisi - <?= $escape($schedule['teacher_name']) ?> | SI-SUPERVISI</title>
    <?php if ($isPdfDownload): ?>
        <style>
            @page{size:A4;margin:12mm}
            body{font-family:"DejaVu Sans",sans-serif;font-size:9pt;color:#212529}
            .wrapper,.content{display:block;width:100%;min-height:0;padding:0}
            .sidebar,.report-actions{display:none!important}
            .panel-card{padding:10px;border:1px solid #dee2e6;margin:10px 0}
            .report-card{page-break-inside:auto}
            .report-card h2{page-break-after:avoid}
            .row{display:block;width:100%}
            .col-md-3,.col-md-4,.col-md-5,.col-md-6{display:inline-block;vertical-align:top;padding:4px}
            .col-md-3{width:23%}
            .col-md-4{width:31%}
            .col-md-5{width:39%}
            .col-md-6{width:48%}
            table{width:100%;border-collapse:collapse;font-size:8pt}
            thead{display:table-header-group}
            tr{page-break-inside:avoid}
            th,td{border:1px solid #adb5bd;padding:4px;vertical-align:top}
            .table-secondary{background:#e9ecef}
            .small{font-size:8pt}
            .text-muted{color:#6c757d}
            .text-success{color:#198754}
            .report-notes{white-space:pre-wrap}
            .signature-block{text-align:center;page-break-inside:avoid}
            .signature-image{height:86px}
            .signature-image img{max-width:180px;max-height:80px}
            .signature-name{display:inline-block;min-width:150px;border-top:1px solid #6c757d;padding-top:4px}
            h1,h2,h3,h4{margin:0 0 6px}
            hr{border:0;border-top:1px solid #adb5bd;margin:10px 0}
        </style>
    <?php else: ?>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
        <link rel="stylesheet" href="assets/css/style.css?v=report-print-1">
    <?php endif; ?>
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p><?= $isSupervisor ? 'Sistem Informasi<br>Supervisi Pendidikan' : 'Portal Guru' ?></p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?= app_principal_navigation_items($currentUser) ?>
                <?php if ($isSupervisor): ?>
                    <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                    <?php if ($currentUser['role'] === 'supervisor'): ?>
                        <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                    <?php endif; ?>
                <?php else: ?>
                    <li><a href="teacher/dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="teacher/supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                <?php endif; ?>
                <li class="active"><a href="reports.php"><i class="fas fa-chart-column"></i><?= $isSupervisor ? 'Laporan' : 'Laporan Saya' ?></a></li>
                <?php if ($isSupervisor): ?>
                    <li><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <?php endif; ?>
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
            <div class="topbar report-actions">
                <div>
                    <h1 class="h4 mb-0">Laporan Supervisi</h1>
                    <span class="text-muted">Hasil lengkap untuk satu jadwal supervisi.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $currentUser['role'] === 'principal' ? 'Kepala Sekolah · Supervisor' : ($isSupervisor ? 'Supervisor' : 'Guru') ?></span></div>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4 report-actions">
                <a class="btn btn-outline-secondary" href="reports.php"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Daftar Laporan</a>
                <a class="btn btn-outline-success" href="report.php?schedule_id=<?= (int) $scheduleId ?>&amp;download=pdf"><i class="fas fa-file-arrow-down me-1" aria-hidden="true"></i>Unduh PDF</a>
                <button class="btn btn-success" type="button" onclick="window.print()"><i class="fas fa-print me-1" aria-hidden="true"></i>Cetak Laporan</button>
            </div>

            <section class="panel-card mt-4 report-card">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div>
                        <p class="text-success fw-semibold mb-1">SI-SUPERVISI</p>
                        <h2 class="h4 mb-2">Hasil Supervisi Pembelajaran</h2>
                        <?php if (!empty($schoolSettings['school_name'])): ?>
                            <div><strong>Sekolah:</strong> <?= $escape($schoolSettings['school_name']) ?></div>
                        <?php endif; ?>
                        <div><strong>Guru:</strong> <?= $escape($schedule['teacher_name']) ?></div>
                        <div><strong>Mata pelajaran:</strong> <?= $escape($schedule['subject'] ?? '-') ?></div>
                        <div><strong>Kelas:</strong> <?= $escape($schedule['class_name'] ?? 'Belum diisi') ?></div>
                        <div><strong>Tahun ajaran:</strong> <?= $escape($schedule['academic_year'] ?? 'Belum diisi') ?></div>
                        <div><strong>Waktu jadwal:</strong> <?= $escape($formatDate($schedule['scheduled_at'])) ?></div>
                    </div>
                    <div class="text-md-end">
                        <span class="badge bg-success">Selesai</span>
                        <div class="small text-muted mt-2">Dicetak: <?= $escape($printedAt) ?></div>
                    </div>
                </div>

                <hr>
                <div class="row g-3">
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <div class="small text-muted">Tahap observasi</div>
                            <strong>3 dari 3 selesai</strong>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="border rounded p-3 h-100">
                            <div class="small text-muted">Total skor instrumen</div>
                            <?php if ($rubricScoreCount === 0): ?>
                                <strong>Belum ada skor instrumen</strong>
                            <?php else: ?>
                                <strong><?= number_format($rubricTotalScore, 0, ',', '.') ?> / 140</strong>
                                <div class="small text-muted"><?= $rubricScoreCount ?> dari 35 butir utama telah dinilai.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="border rounded p-3 h-100">
                            <div class="small text-muted">Nilai akhir</div>
                            <?php if ($rubricScore === null): ?>
                                <strong>Belum dapat dihitung</strong>
                                <div class="small text-muted">Pastikan seluruh 35 butir utama memiliki skor 1–4.</div>
                            <?php else: ?>
                                <strong><?= number_format($rubricScore, 2, ',', '.') ?>%</strong>
                                <div class="small text-muted">
                                    <?= $rubricCategory ?> (kategori dari pembulatan <?= $roundedRubricScore ?>).
                                    Rumus: total skor / 140 × 100.
                                </div>
                                <div class="small text-muted">Nilai instrumen studi kasus menghitung 35 butir utama; butir tambahan ditampilkan terpisah.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </section>

            <?php foreach ($stages as $stageKey => $stageLabel): ?>
                <?php $observation = $observationsByStage[$stageKey]; ?>
                <section class="panel-card mt-4 report-card">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <h2 class="h5 mb-1"><?= $escape($stageLabel) ?></h2>
                            <span class="small text-muted">Tanggal observasi: <?= $escape($formatDate($observation['observed_at'])) ?></span>
                            <div class="small text-muted">Dicatat oleh: <?= $escape($observation['observer_name'] ?? 'Tidak tersedia') ?></div>
                        </div>
                        <?php if ($observation['average'] !== null): ?>
                            <span class="badge bg-success-subtle text-success-emphasis">
                                Rata-rata tahap: <?= number_format($observation['average'], 2, ',', '.') ?>%
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="mt-3">
                        <h3 class="h6">Catatan umum</h3>
                        <div class="border rounded p-3 report-notes"><?= $observation['notes'] !== null && trim($observation['notes']) !== '' ? $escape($observation['notes']) : '<span class="text-muted">Tidak ada catatan umum.</span>' ?></div>
                    </div>
                    <?php if ($stageKey === 'follow_up'): ?>
                        <div class="mt-3">
                            <h3 class="h6">Rekomendasi tindak lanjut</h3>
                            <div class="border rounded p-3 report-notes"><?= $observation['recommendations'] !== null && trim($observation['recommendations']) !== '' ? $escape($observation['recommendations']) : '<span class="text-muted">Belum ada rekomendasi.</span>' ?></div>
                        </div>
                    <?php endif; ?>

                    <div class="table-responsive mt-3">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Indikator</th>
                                    <th class="text-end">Skor</th>
                                    <th class="text-end">Maksimum</th>
                                    <th class="text-end">Capaian</th>
                                    <th>Catatan indikator</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($observation['scores'] === []): ?>
                                    <tr><td colspan="5" class="text-center text-muted">Tidak ada skor indikator pada tahap ini.</td></tr>
                                <?php else: ?>
                                    <?php $previousScoreGroup = null; ?>
                                    <?php foreach ($observation['scores'] as $score): ?>
                                        <?php
                                        $scoreGroup = $stageKey === 'class_observation'
                                            ? (substr((string) $score['code'], 0, 2) === 'A-' ? 'A-' : (substr((string) $score['code'], 0, 2) === 'B-' ? 'B-' : 'other'))
                                            : null;
                                        $scoreGroupLabel = $scoreGroup === 'A-'
                                            ? 'A. Pra Pembelajaran'
                                            : ($scoreGroup === 'B-' ? 'B. Kegiatan Inti' : 'Butir lainnya / riwayat');
                                        ?>
                                        <?php if ($stageKey === 'class_observation' && $scoreGroup !== $previousScoreGroup): ?>
                                            <tr><th colspan="5" class="table-secondary"><?= $escape($scoreGroupLabel) ?></th></tr>
                                            <?php $previousScoreGroup = $scoreGroup; ?>
                                        <?php endif; ?>
                                        <tr>
                                            <td>
                                                <strong><?= $escape($score['name']) ?></strong>
                                                <div class="small text-muted"><?= $escape($score['code']) ?></div>
                                            </td>
                                            <td class="text-end"><?= number_format($score['score'], 2, ',', '.') ?></td>
                                            <td class="text-end"><?= number_format($score['max_score'], 2, ',', '.') ?></td>
                                            <td class="text-end"><?= $score['attainment'] === null ? '-' : number_format($score['attainment'], 2, ',', '.') . '%' ?></td>
                                            <td><?= $score['notes'] !== null && trim($score['notes']) !== '' ? $escape($score['notes']) : '-' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endforeach; ?>

            <?php if ($canViewSupervisionDocuments): ?>
                <section class="panel-card mt-4 report-card">
                    <h2 class="h5 mb-3">Dokumentasi Pendukung</h2>
                    <?php
                    $documentLabels = [
                        'lesson_plan' => 'RPP / Modul Ajar',
                        'classroom_photo' => 'Foto Pembelajaran',
                    ];
                    ?>
                    <?php foreach ($documentLabels as $category => $label): ?>
                        <div class="mb-3">
                            <h3 class="h6"><?= $escape($label) ?></h3>
                            <?php if ($documentsByCategory[$category] === []): ?>
                                <p class="small text-muted mb-0">Belum ada lampiran.</p>
                            <?php else: ?>
                                <ul class="mb-0">
                                    <?php foreach ($documentsByCategory[$category] as $document): ?>
                                        <li class="mb-2">
                                            <?php if (!$isPdfDownload && $category === 'classroom_photo'): ?>
                                                <img
                                                    src="supervision-document.php?id=<?= (int) $document['id'] ?>"
                                                    alt="Foto pembelajaran: <?= $escape($document['original_name']) ?>"
                                                    class="img-thumbnail me-2"
                                                    style="max-width: 120px; max-height: 90px"
                                                >
                                            <?php endif; ?>
                                            <strong><?= $escape($document['original_name']) ?></strong>
                                            <span class="small text-muted">
                                                (<?= number_format((int) $document['file_size'] / (1024 * 1024), 2, ',', '.') ?> MB)
                                            </span>
                                            <?php if (!$isPdfDownload): ?>
                                                <?php if ($document['mime_type'] === 'application/pdf'): ?>
                                                    <a href="supervision-document.php?id=<?= (int) $document['id'] ?>&amp;view=1" target="_blank" rel="noopener">Pratinjau PDF</a>
                                                <?php endif; ?>
                                                <a href="supervision-document.php?id=<?= (int) $document['id'] ?>&amp;download=1">Unduh</a>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($isPdfDownload): ?>
                        <p class="small text-muted mb-0">Berkas lampiran tetap tersimpan privat di aplikasi dan tidak disatukan ke dalam PDF ini.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="panel-card mt-4 report-card">
                <h2 class="h5 mb-4">Pengesahan</h2>
                <div class="row g-4 text-center">
                    <div class="col-md-<?= $hasPrincipalSignatory ? '4' : '6' ?>">
                        <div class="signature-block">
                            <div>Guru yang disupervisi</div>
                            <div class="signature-image">
                                <?php if ($teacherSignatureUserId !== null): ?>
                                    <img src="<?= $escape($teacherSignatureSource) ?>" alt="Tanda tangan guru">
                                <?php endif; ?>
                            </div>
                            <div class="signature-name"><?= $escape($schedule['teacher_name']) ?></div>
                        </div>
                    </div>
                    <div class="col-md-<?= $hasPrincipalSignatory ? '4' : '6' ?>">
                        <div class="signature-block">
                            <div>Supervisor</div>
                            <div class="signature-image">
                                <?php if ($supervisorSignatureUserId !== null): ?>
                                    <img src="<?= $escape($supervisorSignatureSource) ?>" alt="Tanda tangan supervisor">
                                <?php endif; ?>
                            </div>
                            <div class="signature-name"><?= $escape($schedule['reviewer_name'] ?? 'Supervisor') ?></div>
                        </div>
                    </div>
                    <?php if ($hasPrincipalSignatory): ?>
                        <div class="col-md-4">
                            <div class="signature-block">
                                <div>Kepala Sekolah</div>
                                <div class="signature-image">
                                    <?php if ($schoolSignatureSource !== null): ?>
                                        <img src="<?= $escape($schoolSignatureSource) ?>" alt="Tanda tangan kepala sekolah">
                                    <?php endif; ?>
                                </div>
                                <div class="signature-name"><?= $escape($principalName) ?></div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <p class="small text-muted mt-4 mb-0">
                    Gambar tanda tangan hanya ditampilkan setelah pemilik mengunggah dan menyetujui penggunaannya.
                    Gambar tersebut bukan tanda tangan elektronik tersertifikasi.
                </p>
            </section>
            <p class="small text-muted mt-4 report-actions">Dicetak oleh <?= $escape($currentUser['name']) ?>.</p>
        </main>
    </div>
</body>
</html>
<?php
$reportHtml = ob_get_clean();
if (!is_string($reportHtml)) {
    http_response_code(500);
    exit('Laporan gagal disiapkan.');
}
if (!$isPdfDownload) {
    echo $reportHtml;
    exit;
}

$pdfOptions = new \Dompdf\Options();
$pdfOptions->set('isRemoteEnabled', false);
$pdfOptions->set('defaultFont', 'DejaVu Sans');
$pdfOptions->set('chroot', dirname(__DIR__));
$dompdf = new \Dompdf\Dompdf($pdfOptions);
$dompdf->loadHtml($reportHtml, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
header('Cache-Control: private, no-store');
$dompdf->stream($downloadFilename, ['Attachment' => true]);
exit;
