<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/audit_log.php';
require_once __DIR__ . '/../includes/teacher_csv_import.php';

$pageFlash = $_SESSION['teacher_import_flash'] ?? null;
unset($_SESSION['teacher_import_flash']);
$errors = [];
$previewRows = [];
$pendingToken = null;
$pending = $_SESSION['teacher_csv_import_pending'] ?? null;
if (
    is_array($pending)
    && (
        !isset($pending['created_at'], $pending['token'], $pending['rows'])
        || !is_int($pending['created_at'])
        || time() - $pending['created_at'] > 900
        || !is_array($pending['rows'])
    )
) {
    unset($_SESSION['teacher_csv_import_pending']);
    $pending = null;
    $pageFlash = [
        'type' => 'warning',
        'message' => 'Pratinjau impor kedaluwarsa. Unggah kembali file CSV untuk melanjutkan.',
    ];
}

$redirectWithFlash = static function (string $type, string $message): void {
    $_SESSION['teacher_import_flash'] = ['type' => $type, 'message' => $message];
    header('Location: import-teachers.php');
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'preview') {
        unset($_SESSION['teacher_csv_import_pending']);
        $pending = null;
        $upload = $_FILES['csv_file'] ?? null;
        if (!is_array($upload) || !isset($upload['error']) || !is_int($upload['error'])) {
            $errors[] = ['row' => 1, 'message' => 'File CSV tidak diterima dengan benar.'];
        } elseif ($upload['error'] !== UPLOAD_ERR_OK) {
            $uploadMessages = [
                UPLOAD_ERR_INI_SIZE => 'File melebihi batas upload PHP pada server.',
                UPLOAD_ERR_FORM_SIZE => 'File melebihi batas ukuran formulir.',
                UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian. Coba unggah ulang.',
                UPLOAD_ERR_NO_FILE => 'Pilih file CSV terlebih dahulu.',
                UPLOAD_ERR_NO_TMP_DIR => 'Direktori sementara upload tidak tersedia.',
                UPLOAD_ERR_CANT_WRITE => 'Server gagal menyimpan file upload sementara.',
                UPLOAD_ERR_EXTENSION => 'Ekstensi PHP menghentikan proses upload.',
            ];
            $errors[] = [
                'row' => 1,
                'message' => $uploadMessages[$upload['error']] ?? 'Upload CSV gagal.',
            ];
        } elseif (
            !isset($upload['name'], $upload['tmp_name'])
            || !is_string($upload['name'])
            || strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv'
            || !is_string($upload['tmp_name'])
            || !is_uploaded_file($upload['tmp_name'])
        ) {
            $errors[] = ['row' => 1, 'message' => 'Pilih file CSV hasil ekspor UTF-8 yang valid.'];
        } else {
            try {
                $parsed = app_parse_teacher_csv($pdo, $upload['tmp_name']);
                $errors = $parsed['errors'];
                $previewRows = $parsed['rows'];
                if ($errors === [] && $previewRows !== []) {
                    $pendingToken = bin2hex(random_bytes(32));
                    $_SESSION['teacher_csv_import_pending'] = [
                        'created_at' => time(),
                        'token' => $pendingToken,
                        'rows' => $previewRows,
                    ];
                    $pending = $_SESSION['teacher_csv_import_pending'];
                }
            } catch (Throwable $exception) {
                error_log('Unable to preview teacher CSV import: ' . $exception->getMessage());
                $errors[] = ['row' => 1, 'message' => 'File CSV tidak dapat diproses. Periksa file lalu coba lagi.'];
            }
        }
    } elseif ($action === 'confirm') {
        $submittedToken = $_POST['pending_token'] ?? null;
        if (
            !is_array($pending)
            || !is_string($submittedToken)
            || !isset($pending['token'], $pending['rows'])
            || !is_string($pending['token'])
            || !hash_equals($pending['token'], $submittedToken)
        ) {
            unset($_SESSION['teacher_csv_import_pending']);
            $redirectWithFlash('warning', 'Pratinjau impor tidak valid atau sudah digunakan. Unggah kembali file CSV.');
        }
        if (time() - $pending['created_at'] > 900) {
            unset($_SESSION['teacher_csv_import_pending']);
            $redirectWithFlash('warning', 'Pratinjau impor kedaluwarsa. Unggah kembali file CSV untuk melanjutkan.');
        }

        $rowsToImport = $pending['rows'];
        unset($_SESSION['teacher_csv_import_pending']);
        try {
            $importResult = app_commit_teacher_csv_import($pdo, $rowsToImport, $currentUser);
            $message = $importResult['imported'] . ' profil guru berhasil diimpor. Profil menunggu penetapan Supervisor oleh Kepala Sekolah.';
            if ($importResult['linked'] > 0) {
                $message .= ' ' . $importResult['linked'] . ' akun Guru juga ditautkan.';
            }
            $redirectWithFlash('success', $message);
        } catch (DomainException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $redirectWithFlash('warning', $exception->getMessage());
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Unable to import teacher CSV: ' . $exception->getMessage());
            $redirectWithFlash(
                'danger',
                'Impor gagal atau hasilnya belum dapat dipastikan. Periksa daftar guru sebelum mengunggah ulang file.'
            );
        }
    } else {
        http_response_code(400);
        exit('Aksi impor tidak valid.');
    }
}

if (
    $pendingToken === null
    && is_array($pending)
    && isset($pending['token'], $pending['rows'])
    && is_string($pending['token'])
    && is_array($pending['rows'])
) {
    $pendingToken = $pending['token'];
    $previewRows = $pending['rows'];
}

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
    <title>Impor Data Guru | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="assets/css/style.css">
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
                <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                <li class="active"><a href="import-teachers.php"><i class="fas fa-file-import"></i>Impor CSV Guru</a></li>
                <li><a href="link-teacher-accounts.php"><i class="fas fa-link"></i>Tautkan Akun Guru</a></li>
                <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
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
                    <h1 class="h4 mb-0">Impor Data Guru</h1>
                    <span class="text-muted">Tambahkan profil dari file CSV tanpa membuat akun portal.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Supervisor</span></div>
                </div>
            </div>

            <?php if (is_array($pageFlash) && isset($pageFlash['type'], $pageFlash['message'])): ?>
                <div class="alert alert-<?= $escape($pageFlash['type']) ?> mt-4" role="status">
                    <?= $escape($pageFlash['message']) ?>
                </div>
            <?php endif; ?>

            <?php if ($errors !== []): ?>
                <div class="alert alert-danger mt-4" role="alert">
                    <strong>CSV belum dapat diimpor.</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error): ?>
                            <li>Baris <?= (int) $error['row'] ?>: <?= $escape($error['message']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="mt-2">Perbaiki file lalu unggah ulang. Tidak ada baris yang disimpan.</div>
                </div>
            <?php endif; ?>

            <section class="panel-card mt-4">
                <h2 class="h5">1. Siapkan file CSV</h2>
                <p>Template berisi kolom <code>nama</code>, <code>jenis_identitas</code>, <code>nomor_identitas</code>, <code>mata_pelajaran</code>, <code>email</code>, <code>telepon</code>, dan <code>username</code> opsional. Urutan kolom boleh diubah dan pemisah koma atau titik koma diterima.</p>
                <p>Jenis identitas harus NIP (18 digit), NUPTK (16 digit), atau lainnya (maksimal 50 karakter). Nomor identitas wajib diisi dan harus unik di seluruh profil Guru. Kolom <code>username</code> hanya diisi untuk menautkan akun Guru aktif yang sudah dibuat; kosongkan untuk mengimpor profil saja. Template lama dengan kolom <code>nip</code> tetap dianggap NIP dan harus berisi 18 digit. Simpan file dengan encoding UTF-8.</p>
                <p>Profil hasil impor belum dapat diakses oleh Supervisor sampai Kepala Sekolah menetapkan tepat satu Supervisor untuk Guru tersebut.</p>
                <a class="btn btn-outline-success mb-3" href="assets/template-guru.csv" download>
                    <i class="fas fa-download me-1" aria-hidden="true"></i>Unduh template CSV
                </a>
                <form method="post" action="import-teachers.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <div class="mb-3">
                        <label class="form-label" for="csv_file">File CSV (maksimal 2 MB dan 500 baris)</label>
                        <input class="form-control" type="file" id="csv_file" name="csv_file" accept=".csv,text/csv" required>
                    </div>
                    <button class="btn btn-success" type="submit">
                        <i class="fas fa-eye me-1" aria-hidden="true"></i>Validasi dan pratinjau
                    </button>
                    <a class="btn btn-outline-secondary" href="guru.php">Kembali ke Data Guru</a>
                </form>
            </section>

            <?php if ($previewRows !== []): ?>
                <section class="panel-card mt-4">
                    <h2 class="h5">2. Pratinjau data</h2>
                    <p><?= count($previewRows) ?> profil valid ditemukan. Akun portal tidak dibuat; username yang diisi akan ditautkan pada transaksi yang sama. Semua profil menunggu penetapan Supervisor oleh Kepala Sekolah.</p>
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                                <tr>
                                    <th>Baris CSV</th>
                                    <th>Nama</th>
                                    <th>Jenis Identitas</th>
                                    <th>Nomor Identitas</th>
                                    <th>Mata Pelajaran</th>
                                    <th>Email</th>
                                    <th>Telepon</th>
                                    <th>Username</th>
                                    <th>Nama Akun Saat Ini</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($previewRows as $row): ?>
                                    <tr>
                                        <td><?= (int) $row['csv_row'] ?></td>
                                        <td><?= $escape($row['name']) ?></td>
                                        <td><?= $escape(app_teacher_identity_types()[$row['identity_type']] ?? $row['identity_type']) ?></td>
                                        <td><?= $escape($row['employee_number']) ?></td>
                                        <td><?= $escape($row['subject'] !== '' ? $row['subject'] : '-') ?></td>
                                        <td><?= $escape($row['email'] !== '' ? $row['email'] : '-') ?></td>
                                        <td><?= $escape($row['phone'] !== '' ? $row['phone'] : '-') ?></td>
                                        <td><?= $escape($row['username'] !== '' ? $row['username'] : 'Tidak ditautkan') ?></td>
                                        <td><?= $escape($row['account_name'] !== '' ? $row['account_name'] : '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($pendingToken !== null): ?>
                        <form method="post" action="import-teachers.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="confirm">
                            <input type="hidden" name="pending_token" value="<?= $escape($pendingToken) ?>">
                            <button class="btn btn-success" type="submit">
                                <i class="fas fa-check me-1" aria-hidden="true"></i>Konfirmasi dan impor <?= count($previewRows) ?> profil
                            </button>
                        </form>
                        <p class="form-text mt-2 mb-0">Pratinjau berlaku selama 15 menit. Jika ada konflik data baru, seluruh impor dibatalkan.</p>
                    <?php else: ?>
                        <div class="alert alert-warning mb-0" role="status">Ada kesalahan pada file. Perbaiki dan unggah ulang sebelum mengimpor.</div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
