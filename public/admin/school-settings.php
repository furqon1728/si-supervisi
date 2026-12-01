<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';

$settingsStatement = $pdo->prepare(
    'SELECT school_name, principal_name, principal_signature_path, principal_signature_consent_at,
            updated_by_user_id
     FROM school_settings
     WHERE id = 1
     LIMIT 1'
);
$settingsStatement->execute();
$settings = $settingsStatement->fetch(PDO::FETCH_ASSOC);
if ($settings === false) {
    http_response_code(500);
    exit('Pengaturan sekolah belum diinisialisasi. Jalankan migrasi database terlebih dahulu.');
}

$flash = $_SESSION['school_settings_flash'] ?? null;
unset($_SESSION['school_settings_flash']);
$setupFlash = $_SESSION['admin_school_setup_flash'] ?? null;
unset($_SESSION['admin_school_setup_flash']);
$oldValues = is_array($flash['old'] ?? null) ? $flash['old'] : [];
$configuredPrincipalName = !empty($settings['updated_by_user_id'])
    ? (string) ($settings['principal_name'] ?? '')
    : '';
$values = [
    'school_name' => $oldValues['school_name'] ?? ($settings['school_name'] ?? ''),
    'principal_name' => $oldValues['principal_name'] ?? $configuredPrincipalName,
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
    <title>Data Sekolah | SI-SUPERVISI</title>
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
                <p>Administrasi Sistem</p>
            </div>
            <ul class="menu-list">
                <li><a href="dashboard.php"><i class="fas fa-gauge"></i>Dashboard Admin</a></li>
                <li><a href="users.php"><i class="fas fa-users-gear"></i>Kelola Pengguna</a></li>
                <li class="active"><a href="school-settings.php"><i class="fas fa-school"></i>Data Sekolah</a></li>
                <li><a href="activity-log.php"><i class="fas fa-clock-rotate-left"></i>Riwayat Aktivitas</a></li>
                <li><a href="backup.php"><i class="fas fa-database"></i>Backup Data</a></li>
                <li><a href="../profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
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
                    <h1 class="h4 mb-0">Data Sekolah</h1>
                    <span class="text-muted">Informasi ini ditampilkan pada laporan supervisi.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Administrator Sistem</span></div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['type'], $flash['message'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>
            <?php if (is_array($setupFlash) && isset($setupFlash['type'], $setupFlash['message'])): ?>
                <div class="alert alert-<?= $escape($setupFlash['type']) ?> mt-4" role="alert">
                    <strong>Pengaturan awal admin</strong><br>
                    <?= $escape($setupFlash['message']) ?>
                </div>
            <?php endif; ?>

            <section class="panel-card mt-4">
                <form method="post" action="../../actions/school_settings.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="school_name">Nama sekolah</label>
                            <input class="form-control" id="school_name" name="school_name" maxlength="150" value="<?= $escape($values['school_name']) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="principal_name">Nama kepala sekolah</label>
                            <input class="form-control" id="principal_name" name="principal_name" maxlength="150" value="<?= $escape($values['principal_name']) ?>" required>
                            <div class="form-text">Nama ini hanya dicantumkan setelah admin menyimpan Data Sekolah. Kepala sekolah tidak perlu memiliki akun terpisah.</div>
                        </div>
                        <div class="col-12">
                            <hr>
                            <h2 class="h5">Tanda Tangan Kepala Sekolah</h2>
                            <?php if (!empty($settings['principal_signature_path']) && !empty($settings['principal_signature_consent_at'])): ?>
                                <div class="signature-preview mb-2">
                                    <img src="../school-media.php" alt="Tanda tangan kepala sekolah tersimpan">
                                </div>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" id="remove_signature" name="remove_signature" value="1">
                                    <label class="form-check-label" for="remove_signature">Hapus tanda tangan saat menyimpan</label>
                                </div>
                            <?php else: ?>
                                <p class="text-muted">Belum ada tanda tangan kepala sekolah.</p>
                            <?php endif; ?>
                            <label class="form-label" for="principal_signature">Unggah gambar JPG atau PNG (maksimal 2 MB)</label>
                            <input class="form-control" type="file" id="principal_signature" name="principal_signature" accept=".jpg,.jpeg,.png,image/jpeg,image/png">
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" id="signature_consent" name="signature_consent" value="1">
                                <label class="form-check-label" for="signature_consent">
                                    Saya telah memperoleh persetujuan kepala sekolah untuk menggunakan gambar tanda tangan ini pada laporan supervisi.
                                </label>
                            </div>
                            <div class="form-text">Gambar tanda tangan hanya digunakan setelah persetujuan dikonfirmasi dan bukan tanda tangan elektronik tersertifikasi.</div>
                        </div>
                    </div>
                    <button class="btn btn-success mt-4" type="submit"><i class="fas fa-floppy-disk me-1" aria-hidden="true"></i>Simpan Data Sekolah</button>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
