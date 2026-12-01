<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';

$flash = $_SESSION['indicator_flash'] ?? null;
unset($_SESSION['indicator_flash']);
$indicators = $pdo->query(
    'SELECT i.id, i.code, i.name, i.description, i.max_score,
            i.sort_order, i.is_active,
            (SELECT COUNT(*) FROM observation_scores os WHERE os.indicator_id = i.id) AS score_count
     FROM indicators i
     WHERE i.is_active = 1
        OR i.code NOT LIKE \'CONTOH-%\'
        OR EXISTS (SELECT 1 FROM observation_scores os WHERE os.indicator_id = i.id)
     ORDER BY i.is_active DESC, i.sort_order ASC, i.id ASC'
)->fetchAll(PDO::FETCH_ASSOC);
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
    <title>Indikator Penilaian | SI-SUPERVISI</title>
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
                <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                <li class="active"><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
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
                    <h1 class="h4 mb-0">Indikator Penilaian</h1>
                    <span class="text-muted">Kelola butir instrumen studi kasus.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Supervisor</span></div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>

            <div class="alert alert-info mt-4" role="note">
                Instrumen studi kasus ini terdiri dari 35 butir yang dinilai saat observasi kelas,
                masing-masing dengan skala 1–4 (maksimum 140). Pra-observasi dan tindak lanjut hanya berupa catatan.
                Setelah butir memiliki nilai observasi, kriterianya dikunci agar riwayat penilaian tidak berubah.
            </div>

            <section class="panel-card mt-4">
                <h2 class="h5 mb-3">Tambah Butir Tambahan</h2>
                <form class="row g-3 align-items-end" method="post" action="../actions/indicators.php">
                    <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="max_score" value="4">
                    <div class="col-md-3">
                        <label class="form-label" for="new_code">Kode unik</label>
                        <input class="form-control" id="new_code" name="code" maxlength="50" pattern="[A-Za-z0-9._\-]+" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="new_name">Nama butir</label>
                        <input class="form-control" id="new_name" name="name" maxlength="200" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="new_description">Deskripsi / panduan</label>
                        <input class="form-control" id="new_description" name="description" maxlength="5000">
                    </div>
                    <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                        <span class="small text-muted">Skala 1–4. Butir tambahan ditampilkan terpisah dan tidak masuk perhitungan 35 butir inti / maksimum 140.</span>
                        <button class="btn btn-success" type="submit">Tambah Butir</button>
                    </div>
                </form>
            </section>

            <section class="panel-card mt-4">
                <h2 class="h5 mb-2">Butir Instrumen Aktif dan Riwayat (<?= count($indicators) ?>)</h2>
                <p class="small text-muted">Butir arsip lama tanpa riwayat tidak ditampilkan. Skala semua butir aktif tetap 1–4.</p>
                <?php if ($indicators === []): ?>
                    <p class="text-center text-muted py-4 mb-0">Belum ada butir. Tambahkan butir instrumen terlebih dahulu.</p>
                <?php else: ?>
                    <?php $previousGroup = null; ?>
                    <?php foreach ($indicators as $indicator): ?>
                        <?php
                        $used = (int) $indicator['score_count'] > 0;
                        $official = preg_match('/\A(?:A-[123][a-e]|B-[4-7][a-e])\z/', (string) $indicator['code']) === 1;
                        $group = substr((string) $indicator['code'], 0, 2);
                        $groupLabel = $group === 'A-' ? 'A. Pra Pembelajaran' : ($group === 'B-' ? 'B. Kegiatan Inti' : 'Butir Lain / Riwayat');
                        $scaleLabel = (float) $indicator['max_score'] === 4.0
                            ? 'Skala 1–4'
                            : 'Arsip · maksimum ' . number_format((float) $indicator['max_score'], 0, ',', '.');
                        ?>
                        <?php if ($group !== $previousGroup): ?>
                            <h3 class="h6 mt-4 mb-3"><?= $escape($groupLabel) ?></h3>
                            <?php $previousGroup = $group; ?>
                        <?php endif; ?>
                        <form class="border rounded p-3 mb-3" method="post" action="../actions/indicators.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="id" value="<?= (int) $indicator['id'] ?>">
                            <input type="hidden" name="max_score" value="4">
                            <div class="row g-3 align-items-end">
                                <div class="col-md-2">
                                    <label class="form-label small" for="code_<?= (int) $indicator['id'] ?>">Kode</label>
                                    <input class="form-control" id="code_<?= (int) $indicator['id'] ?>" name="code" maxlength="50" value="<?= $escape($indicator['code']) ?>" <?= ($used || $official) ? 'readonly' : 'required' ?>>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small" for="name_<?= (int) $indicator['id'] ?>">Butir</label>
                                    <input class="form-control" id="name_<?= (int) $indicator['id'] ?>" name="name" maxlength="200" value="<?= $escape($indicator['name']) ?>" <?= $used ? 'readonly' : 'required' ?>>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label small" for="description_<?= (int) $indicator['id'] ?>">Deskripsi</label>
                                    <input class="form-control" id="description_<?= (int) $indicator['id'] ?>" name="description" maxlength="5000" value="<?= $escape($indicator['description'] ?? '') ?>" <?= $used ? 'readonly' : '' ?>>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">Skala</label>
                                    <div class="form-control bg-light"><?= $escape($scaleLabel) ?></div>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small" for="sort_<?= (int) $indicator['id'] ?>">Urutan</label>
                                    <input class="form-control" type="number" id="sort_<?= (int) $indicator['id'] ?>" name="sort_order" min="0" max="2147483647" value="<?= (int) $indicator['sort_order'] ?>" <?= $used ? 'readonly' : 'required' ?>>
                                </div>
                                <div class="col-md-9 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <span class="small text-muted">
                                        <?= $used ? 'Sudah digunakan; kriteria terkunci untuk menjaga riwayat.' : ($official ? 'Butir utama instrumen; kode dan status aktif dikunci.' : 'Belum digunakan; kriteria masih dapat diubah.') ?>
                                        · <?= (int) $indicator['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?>
                                    </span>
                                    <div class="d-flex gap-2">
                                        <?php if (!$used): ?>
                                            <button class="btn btn-outline-success" type="submit" name="action" value="update">Simpan</button>
                                        <?php endif; ?>
                                        <?php if (!$official): ?>
                                            <button class="btn <?= (int) $indicator['is_active'] === 1 ? 'btn-outline-danger' : 'btn-outline-primary' ?>" type="submit" name="action" value="toggle" <?= (int) $indicator['is_active'] === 0 && (float) $indicator['max_score'] !== 4.0 ? 'disabled' : '' ?>>
                                                <?= (int) $indicator['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
