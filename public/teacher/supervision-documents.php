<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['teacher']);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/supervision_documents.php';
require_once __DIR__ . '/../../includes/teacher_profile.php';

app_require_teacher_profile($pdo, $currentUser);

$teacherStatement = $pdo->prepare(
    'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
);
$teacherStatement->execute(['user_id' => $currentUser['id']]);
$teacherId = $teacherStatement->fetchColumn();
if ($teacherId === false) {
    header('Location: ../profile.php?setup=1');
    exit;
}

$schedulesStatement = $pdo->prepare(
    "SELECT id, class_name, academic_year, semester, scheduled_at, status
     FROM schedules
     WHERE teacher_id = :teacher_id AND status IN ('approved', 'completed')
     ORDER BY scheduled_at DESC, id DESC"
);
$schedulesStatement->execute(['teacher_id' => $teacherId]);
$schedules = $schedulesStatement->fetchAll(PDO::FETCH_ASSOC);
$scheduleId = null;
if (array_key_exists('schedule_id', $_GET)) {
    $scheduleId = filter_var($_GET['schedule_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($scheduleId === false) {
        http_response_code(400);
        exit('ID jadwal tidak valid.');
    }
}
$schedule = null;
$documentsByCategory = [
    'lesson_plan' => null,
    'classroom_photo' => [],
];
if ($scheduleId !== null) {
    $scheduleStatement = $pdo->prepare(
        "SELECT id, class_name, academic_year, semester, scheduled_at, status
         FROM schedules
         WHERE id = :id
           AND teacher_id = :teacher_id
           AND status IN ('approved', 'completed')
         LIMIT 1"
    );
    $scheduleStatement->execute([
        'id' => $scheduleId,
        'teacher_id' => $teacherId,
    ]);
    $schedule = $scheduleStatement->fetch(PDO::FETCH_ASSOC);
    if ($schedule === false) {
        http_response_code(404);
        exit('Jadwal tidak ditemukan atau belum disetujui.');
    }

    $documentStatement = $pdo->prepare(
        'SELECT id, category, original_name, mime_type, file_size, uploaded_by_user_id,
                review_status, review_notes, reviewed_at, created_at
         FROM supervision_documents
         WHERE schedule_id = :schedule_id
         ORDER BY created_at ASC, id ASC'
    );
    $documentStatement->execute(['schedule_id' => $scheduleId]);
    foreach ($documentStatement->fetchAll(PDO::FETCH_ASSOC) as $document) {
        if ($document['category'] === 'lesson_plan') {
            $documentsByCategory['lesson_plan'] = $document;
        } else {
            $documentsByCategory['classroom_photo'][] = $document;
        }
    }
}

$flash = $_SESSION['supervision_document_flash'] ?? null;
unset($_SESSION['supervision_document_flash']);
$isCurrentFlash = is_array($flash)
    && $schedule !== null
    && (int) ($flash['schedule_id'] ?? 0) === (int) $schedule['id'];
$policy = app_supervision_document_policy();
$reviewLabels = [
    'pending' => ['Menunggu telaah supervisor', 'warning'],
    'approved' => ['Disetujui', 'success'],
    'revision_requested' => ['Perlu direvisi', 'danger'],
    'not_required' => ['Dokumentasi tersimpan', 'secondary'],
];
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
    <title>Dokumen Supervisi | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p>Portal Guru</p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                <li><a href="../profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <li><a href="../schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li class="active"><a href="supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                <li><a href="../reports.php"><i class="fas fa-chart-column"></i>Laporan Saya</a></li>
                <li><a href="../change-password.php"><i class="fas fa-key"></i>Ubah Kata Sandi</a></li>
                <hr>
                <li>
                    <form method="post" action="../logout.php">
                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                        <button type="submit"><i class="fas fa-right-from-bracket"></i>Keluar</button>
                    </form>
                </li>
            </ul>
        </aside>

        <main class="content">
            <div class="topbar">
                <div>
                    <h1 class="h4 mb-0">Dokumen Supervisi</h1>
                    <span class="text-muted">Unggah RPP untuk ditelaah dan dokumentasi pembelajaran untuk supervisor.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Guru</span></div>
                </div>
            </div>

            <?php if ($isCurrentFlash && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>

            <?php if ($schedule === null): ?>
                <section class="panel-card mt-4">
                    <h2 class="h5 mb-3">Pilih jadwal supervisi</h2>
                    <?php if ($schedules === []): ?>
                        <p class="text-muted mb-0">Belum ada jadwal yang disetujui untuk diunggah dokumennya.</p>
                    <?php else: ?>
                        <div class="list-group">
                            <?php foreach ($schedules as $availableSchedule): ?>
                                <a class="list-group-item list-group-item-action" href="supervision-documents.php?schedule_id=<?= (int) $availableSchedule['id'] ?>">
                                    <strong><?= $escape($availableSchedule['scheduled_at']) ?></strong>
                                    <span class="text-muted">
                                        · <?= $escape($availableSchedule['class_name'] ?? 'Kelas belum diisi') ?>
                                        · <?= $escape($availableSchedule['academic_year'] ?? 'Tahun ajaran belum diisi') ?>
                                        · <?= $escape($availableSchedule['semester'] ?? 'Semester belum diisi') ?>
                                        · <?= $escape($availableSchedule['status'] === 'completed' ? 'Selesai' : 'Disetujui') ?>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4">
                    <div>
                        <strong><?= $escape($schedule['scheduled_at']) ?></strong>
                        <span class="text-muted">
                            · <?= $escape($schedule['class_name'] ?? 'Kelas belum diisi') ?>
                            · <?= $escape($schedule['academic_year'] ?? 'Tahun ajaran belum diisi') ?>
                            · <?= $escape($schedule['semester'] ?? 'Semester belum diisi') ?>
                        </span>
                    </div>
                    <a class="btn btn-outline-secondary" href="supervision-documents.php">Pilih jadwal lain</a>
                </div>

                <section class="panel-card mt-4">
                    <h2 class="h5 mb-2">RPP / Modul Ajar</h2>
                    <p class="text-muted">Unggah satu file PDF atau DOCX, maksimal 10 MB. Supervisor perlu menyetujui RPP sebelum observasi dimulai.</p>
                    <?php $lessonPlan = $documentsByCategory['lesson_plan']; ?>
                    <?php if ($lessonPlan !== null): ?>
                        <?php [$reviewLabel, $reviewColor] = $reviewLabels[$lessonPlan['review_status']] ?? ['Status tidak diketahui', 'secondary']; ?>
                        <div class="border rounded p-3">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <strong class="text-break"><?= $escape($lessonPlan['original_name']) ?></strong>
                                <span class="badge text-bg-<?= $escape($reviewColor) ?>"><?= $escape($reviewLabel) ?></span>
                            </div>
                            <div class="small text-muted mt-1">
                                <?= number_format((int) $lessonPlan['file_size'] / (1024 * 1024), 2, ',', '.') ?> MB
                                · Diunggah <?= $escape($lessonPlan['created_at']) ?>
                            </div>
                            <?php if (!empty($lessonPlan['review_notes'])): ?>
                                <div class="alert alert-warning mt-3 mb-0">
                                    <strong>Catatan supervisor:</strong><br>
                                    <?= nl2br($escape($lessonPlan['review_notes'])) ?>
                                </div>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <?php if ($lessonPlan['mime_type'] === 'application/pdf'): ?>
                                    <a class="btn btn-sm btn-outline-primary" href="../supervision-document.php?id=<?= (int) $lessonPlan['id'] ?>&amp;view=1" target="_blank" rel="noopener">
                                        <i class="fas fa-eye me-1" aria-hidden="true"></i>Pratinjau PDF
                                    </a>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-outline-success" href="../supervision-document.php?id=<?= (int) $lessonPlan['id'] ?>&amp;download=1">
                                    <i class="fas fa-download me-1" aria-hidden="true"></i>Unduh
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($lessonPlan === null || $lessonPlan['review_status'] === 'revision_requested'): ?>
                        <form class="mt-3" method="post" action="../../actions/supervision_documents.php" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="schedule_id" value="<?= (int) $schedule['id'] ?>">
                            <input type="hidden" name="category" value="lesson_plan">
                            <input type="hidden" name="action" value="upload">
                            <label class="form-label" for="lesson_plan_file"><?= $lessonPlan === null ? 'Pilih RPP / Modul Ajar' : 'Unggah RPP revisi' ?></label>
                            <input class="form-control" type="file" id="lesson_plan_file" name="files" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
                            <button class="btn btn-success mt-3" type="submit">
                                <i class="fas fa-upload me-1" aria-hidden="true"></i><?= $lessonPlan === null ? 'Unggah untuk Ditelaah' : 'Kirim Revisi' ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="panel-card mt-4">
                    <h2 class="h5 mb-2">Dokumentasi Pembelajaran</h2>
                    <p class="text-muted">Unggah maksimal 5 foto JPG/PNG/WebP, 5 MB per file. Pastikan dokumentasi sesuai kebijakan privasi sekolah dan izin yang berlaku.</p>
                    <?php foreach ($documentsByCategory['classroom_photo'] as $photo): ?>
                        <div class="d-flex flex-wrap align-items-center gap-3 border rounded p-3 mb-2">
                            <img class="img-thumbnail" src="../supervision-document.php?id=<?= (int) $photo['id'] ?>" alt="Foto pembelajaran: <?= $escape($photo['original_name']) ?>" style="max-width: 120px; max-height: 90px">
                            <div class="flex-grow-1">
                                <strong class="text-break"><?= $escape($photo['original_name']) ?></strong>
                                <div class="small text-muted"><?= number_format((int) $photo['file_size'] / (1024 * 1024), 2, ',', '.') ?> MB</div>
                            </div>
                            <div class="d-flex gap-2">
                                <a class="btn btn-sm btn-outline-success" href="../supervision-document.php?id=<?= (int) $photo['id'] ?>&amp;download=1">Unduh</a>
                                <?php if ((int) $photo['uploaded_by_user_id'] === (int) $currentUser['id']): ?>
                                    <form method="post" action="../../actions/supervision_documents.php">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                        <input type="hidden" name="schedule_id" value="<?= (int) $schedule['id'] ?>">
                                        <input type="hidden" name="category" value="classroom_photo">
                                        <input type="hidden" name="document_id" value="<?= (int) $photo['id'] ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if (count($documentsByCategory['classroom_photo']) < $policy['classroom_photo']['max_files']): ?>
                        <form class="mt-3" method="post" action="../../actions/supervision_documents.php" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="schedule_id" value="<?= (int) $schedule['id'] ?>">
                            <input type="hidden" name="category" value="classroom_photo">
                            <input type="hidden" name="action" value="upload">
                            <label class="form-label" for="classroom_photo_files">Pilih foto pembelajaran</label>
                            <input class="form-control" type="file" id="classroom_photo_files" name="files[]" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple required>
                            <button class="btn btn-success mt-3" type="submit"><i class="fas fa-upload me-1" aria-hidden="true"></i>Unggah Foto</button>
                        </form>
                    <?php else: ?>
                        <p class="small text-muted mb-0">Batas 5 foto sudah tercapai.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
