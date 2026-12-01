<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);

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
    <title>Backup Data | SI-SUPERVISI</title>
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
                <li><a href="school-settings.php"><i class="fas fa-school"></i>Data Sekolah</a></li>
                <li><a href="activity-log.php"><i class="fas fa-clock-rotate-left"></i>Riwayat Aktivitas</a></li>
                <li class="active"><a href="backup.php"><i class="fas fa-database"></i>Backup Data</a></li>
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
                    <h1 class="h4 mb-0">Backup Data</h1>
                    <span class="text-muted">Unduh salinan database dan berkas aplikasi.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Administrator Sistem</span></div>
                </div>
            </div>

            <section class="panel-card mt-4">
                <h2 class="h5">Buat backup</h2>
                <p>Arsip berisi struktur dan data database dalam <code>database.sql</code>, serta semua berkas dalam <code>storage/</code>. File konfigurasi yang memuat kredensial tidak disertakan.</p>
                <div class="alert alert-warning" role="alert">
                    Backup memuat data pribadi dan hash kata sandi. Simpan arsip di tempat aman dan jangan unggah ke folder publik. File sementara di server akan dihapus setelah proses unduhan selesai.
                </div>
                <form method="post" action="download-backup.php">
                    <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirm_backup" value="1" id="confirmBackup" required>
                        <label class="form-check-label" for="confirmBackup">Saya memahami arsip backup berisi data sensitif dan akan menyimpannya dengan aman.</label>
                    </div>
                    <button class="btn btn-success" type="submit">
                        <i class="fas fa-download me-1" aria-hidden="true"></i>Buat dan unduh backup
                    </button>
                </form>
                <p class="form-text mt-3 mb-0">Format arsip <code>.tar.gz</code>. Pemulihan dilakukan manual ke database kosong; halaman ini tidak menimpa atau memulihkan data secara otomatis.</p>
            </section>
        </main>
    </div>
</body>
</html>
