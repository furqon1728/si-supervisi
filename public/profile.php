<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['admin', 'principal', 'supervisor', 'teacher']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/teacher_profile.php';

$isTeacher = $currentUser['role'] === 'teacher';
$profileStatement = $pdo->prepare(
    'SELECT COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(t.email), \'\')) AS email,
            COALESCE(NULLIF(TRIM(u.phone), \'\'), NULLIF(TRIM(t.phone), \'\')) AS phone,
            u.photo_path, u.signature_path, u.signature_consent_at,
            t.id AS teacher_id, t.identity_type, t.employee_number, t.subject
     FROM users u
     LEFT JOIN teachers t ON t.user_id = u.id
     WHERE u.id = :user_id
     LIMIT 1'
);
$profileStatement->execute(['user_id' => $currentUser['id']]);
$profile = $profileStatement->fetch(PDO::FETCH_ASSOC);
if ($profile === false) {
    http_response_code(404);
    exit('Profil tidak ditemukan.');
}

$flash = $_SESSION['profile_flash'] ?? null;
unset($_SESSION['profile_flash']);
$profileGateFlash = $_SESSION['teacher_profile_gate_flash'] ?? null;
unset($_SESSION['teacher_profile_gate_flash']);
$supervisorSignatureGateFlash = $_SESSION['supervisor_signature_gate_flash'] ?? null;
unset($_SESSION['supervisor_signature_gate_flash']);
$teacherProfileStatus = $isTeacher
    ? app_get_teacher_profile_status($pdo, (int) $currentUser['id'])
    : null;
$oldValues = is_array($flash['old'] ?? null) ? $flash['old'] : [];
$values = [
    'name' => $oldValues['name'] ?? $currentUser['name'],
    'email' => $oldValues['email'] ?? ($profile['email'] ?? ''),
    'phone' => $oldValues['phone'] ?? ($profile['phone'] ?? ''),
    'identity_type' => $oldValues['identity_type'] ?? ($profile['identity_type'] ?? ''),
    'employee_number' => $oldValues['employee_number'] ?? ($profile['employee_number'] ?? ''),
    'subject' => $oldValues['subject'] ?? ($profile['subject'] ?? ''),
];
$roleLabels = [
    'admin' => 'Administrator Sistem',
    'principal' => 'Kepala Sekolah',
    'supervisor' => 'Supervisor',
    'teacher' => 'Guru',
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
    <title>Profil Saya | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="assets/css/style.css?v=profile-ui-20261128-2">
</head>
<body>
    <div class="wrapper">
        <aside class="sidebar">
            <div class="logo-section text-center">
                <img class="school-logo" src="assets/images/logo-sekolah.svg" alt="Logo sekolah">
                <h2>SI-SUPERVISI</h2>
                <p><?= $currentUser['role'] === 'admin' ? 'Administrasi Sistem' : ($isTeacher ? 'Portal Guru' : 'Sistem Informasi Supervisi Pendidikan') ?></p>
            </div>
            <ul class="menu-list">
                <?= app_notification_navigation_item($pdo, $currentUser) ?>
                <?php if ($currentUser['role'] === 'admin'): ?>
                    <li><a href="admin/dashboard.php"><i class="fas fa-gauge"></i>Dashboard Admin</a></li>
                    <li><a href="admin/users.php"><i class="fas fa-users-gear"></i>Kelola Pengguna</a></li>
                    <li><a href="admin/school-settings.php"><i class="fas fa-school"></i>Data Sekolah</a></li>
                <?php elseif ($currentUser['role'] === 'principal'): ?>
                    <li><a href="principal/dashboard.php"><i class="fas fa-gauge"></i>Ringkasan Sekolah</a></li>
                    <li><a href="principal/assignments.php"><i class="fas fa-people-arrows-left-right"></i>Penugasan Supervisor</a></li>
                    <li><a href="dashboard.php"><i class="fas fa-clipboard-check"></i>Supervisi Saya</a></li>
                <?php elseif ($isTeacher): ?>
                    <li><a href="teacher/dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li class="active"><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="teacher/supervision-documents.php"><i class="fas fa-file-arrow-up"></i>Dokumen Supervisi</a></li>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan Saya</a></li>
                <?php else: ?>
                    <li><a href="dashboard.php"><i class="fas fa-home"></i>Dashboard</a></li>
                    <li><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                    <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                    <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
                    <li><a href="indicators.php"><i class="fas fa-list-check"></i>Indikator Penilaian</a></li>
                    <li><a href="reports.php"><i class="fas fa-chart-column"></i>Laporan</a></li>
                <?php endif; ?>
                <?php if (!$isTeacher && $currentUser['role'] !== 'admin'): ?>
                    <li class="active"><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
                <?php elseif ($currentUser['role'] === 'admin'): ?>
                    <li class="active"><a href="profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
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
            <div class="topbar">
                <div>
                    <h1 class="h4 mb-0">Pengaturan Profil</h1>
                    <span class="text-muted"><?= $currentUser['role'] === 'admin' ? 'Kelola informasi akun dan foto profil.' : 'Kelola informasi akun, foto, dan tanda tangan.' ?></span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span><?= $escape($roleLabels[$currentUser['role']]) ?></span></div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['type'], $flash['message'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status"><?= $escape($flash['message']) ?></div>
            <?php endif; ?>

            <?php if (is_array($profileGateFlash) && isset($profileGateFlash['type'], $profileGateFlash['message'])): ?>
                <div class="alert alert-<?= $escape($profileGateFlash['type']) ?> mt-4" role="alert">
                    <?= $escape($profileGateFlash['message']) ?>
                </div>
            <?php endif; ?>
            <?php if (is_array($supervisorSignatureGateFlash) && isset($supervisorSignatureGateFlash['type'], $supervisorSignatureGateFlash['message'])): ?>
                <div class="alert alert-<?= $escape($supervisorSignatureGateFlash['type']) ?> mt-4" role="alert">
                    <?= $escape($supervisorSignatureGateFlash['message']) ?>
                </div>
            <?php endif; ?>

            <?php if ($isTeacher): ?>
                <section class="alert <?= $teacherProfileStatus['complete'] ? 'alert-success' : 'alert-info' ?> mt-4" aria-labelledby="teacher-profile-checklist-title">
                    <h2 class="h6 mb-2" id="teacher-profile-checklist-title">
                        <?= $teacherProfileStatus['complete'] ? 'Profil guru lengkap' : 'Lengkapi profil untuk membuka fitur guru' ?>
                    </h2>
                    <?php if (!$teacherProfileStatus['complete']): ?>
                        <p class="mb-2">Data berikut wajib diisi sebelum dashboard, jadwal, dokumen, dan laporan dapat digunakan:</p>
                        <ul class="mb-2">
                            <?php foreach ($teacherProfileStatus['required_fields'] as $field => $label): ?>
                                <li>
                                    <?= $escape($label) ?>:
                                    <strong><?= isset($teacherProfileStatus['missing_fields'][$field]) ? 'Belum diisi' : 'Lengkap' ?></strong>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="mb-2">Data wajib profil sudah lengkap.</p>
                    <?php endif; ?>
                    <?php if (!$teacherProfileStatus['signature_complete']): ?>
                        <p class="small mb-0">Foto profil opsional. Tanda tangan dan persetujuannya juga opsional saat setup, tetapi wajib sebelum mengirim pengajuan jadwal supervisi.</p>
                    <?php else: ?>
                        <p class="small mb-0">Tanda tangan dan persetujuan penggunaan sudah tersimpan.</p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <div class="row g-4 mt-1">
                <aside class="col-lg-4">
                    <section class="panel-card text-center h-100">
                        <?php if (!empty($profile['photo_path'])): ?>
                            <img id="profile-photo-display" class="profile-photo mb-3" src="user-media.php?user_id=<?= (int) $currentUser['id'] ?>&amp;type=photo" alt="Foto profil <?= $escape($values['name']) ?>">
                        <?php else: ?>
                            <img id="profile-photo-display" class="profile-photo mb-3" src="" alt="Pratinjau foto profil" hidden>
                        <?php endif; ?>
                        <div id="profile-photo-placeholder" class="profile-photo-placeholder mb-3" aria-hidden="true" <?= !empty($profile['photo_path']) ? 'hidden' : '' ?>><i class="fas fa-user"></i></div>
                        <h2 class="h5 mb-1"><?= $escape($values['name']) ?></h2>
                        <div class="text-muted"><?= $escape($roleLabels[$currentUser['role']]) ?></div>
                        <div class="small text-muted mt-2">Username: <?= $escape($currentUser['username']) ?></div>
                        <?php if ($isTeacher && $values['subject'] !== ''): ?>
                            <div class="small text-muted"><?= $escape($values['subject']) ?></div>
                        <?php endif; ?>
                        <hr>
                        <p class="small text-start text-muted mb-0">
                            <?= $currentUser['role'] === 'admin'
                                ? 'Foto profil disimpan sebagai berkas privat di server. Database hanya menyimpan jalur berkasnya.'
                                : 'Foto dan tanda tangan disimpan sebagai berkas privat di server. Database hanya menyimpan jalur berkasnya.' ?>
                        </p>
                    </section>
                </aside>

                <section class="col-lg-8">
                    <div class="panel-card">
                        <h2 class="h5 mb-1">Informasi Akun</h2>
                        <p class="text-muted mb-4">Username tidak dapat diubah dari halaman ini.</p>
                        <form id="profile-form" method="post" action="../actions/profile.php" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="name">Nama lengkap</label>
                                    <input class="form-control" id="name" name="name" maxlength="150" value="<?= $escape($values['name']) ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="username">Username</label>
                                    <input class="form-control" id="username" value="<?= $escape($currentUser['username']) ?>" readonly>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="email">Email<?= $isTeacher ? ' (wajib)' : '' ?></label>
                                    <input class="form-control" type="email" id="email" name="email" maxlength="254" value="<?= $escape($values['email']) ?>" <?= $isTeacher ? 'required' : '' ?>>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="phone">Nomor telepon<?= $isTeacher ? ' (wajib)' : '' ?></label>
                                    <input class="form-control" type="tel" id="phone" name="phone" maxlength="30" value="<?= $escape($values['phone']) ?>" <?= $isTeacher ? 'required' : '' ?>>
                                </div>
                                <?php if ($isTeacher): ?>
                                    <div class="col-md-6">
                                        <label class="form-label" for="identity_type">Jenis identitas (wajib)</label>
                                        <select class="form-select" id="identity_type" name="identity_type" required>
                                            <option value="">Pilih jenis identitas</option>
                                            <?php foreach (app_teacher_identity_types() as $identityType => $identityLabel): ?>
                                                <option value="<?= $escape($identityType) ?>" <?= $values['identity_type'] === $identityType ? 'selected' : '' ?>><?= $escape($identityLabel) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="employee_number">Nomor identitas (wajib)</label>
                                        <input class="form-control" id="employee_number" name="employee_number" maxlength="50" value="<?= $escape($values['employee_number']) ?>" required>
                                        <div class="form-text">NIP harus 18 digit; NUPTK harus 16 digit. Untuk jenis lainnya, isi nomor identitas yang digunakan sekolah.</div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="subject">Mata pelajaran (wajib)</label>
                                        <input class="form-control" id="subject" name="subject" maxlength="150" value="<?= $escape($values['subject']) ?>" required>
                                    </div>
                                <?php endif; ?>
                                <div class="col-12">
                                    <hr>
                                    <h3 class="h6">Foto Profil</h3>
                                    <label class="form-label" for="photo">Unggah foto (JPG, PNG, atau WebP; maksimal 3 MB)</label>
                                    <input class="form-control" type="file" id="photo" name="photo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                    <div id="photo-crop-editor" class="photo-crop-editor mt-3" hidden>
                                        <p class="small text-muted mb-2">Geser foto untuk mengatur posisi, lalu gunakan penggeser untuk memperbesar atau memperkecil.</p>
                                        <canvas id="photo-crop-canvas" class="photo-crop-canvas" aria-label="Area potong foto profil"></canvas>
                                        <label class="form-label mt-3 mb-1" for="photo-crop-zoom">Perbesar / perkecil foto</label>
                                        <input class="form-range" type="range" id="photo-crop-zoom" min="1" max="3" step="0.01" value="1">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <button class="btn btn-outline-primary btn-sm" type="button" id="photo-crop-apply">Gunakan hasil crop</button>
                                            <button class="btn btn-outline-secondary btn-sm" type="button" id="photo-crop-cancel">Batal crop</button>
                                        </div>
                                        <p class="small mb-0 mt-2" id="photo-crop-status" role="status" aria-live="polite"></p>
                                    </div>
                                    <?php if (!empty($profile['photo_path'])): ?>
                                        <label class="profile-remove-option mt-3">
                                            <input class="profile-remove-checkbox" type="checkbox" id="remove_photo" name="remove_photo" value="1">
                                            <span>
                                                <strong>Hapus foto profil tersimpan</strong>
                                                <span class="d-block small mt-1">Foto saat ini akan dihapus setelah Anda menyimpan perubahan. Memilih foto baru otomatis membatalkan pilihan ini.</span>
                                            </span>
                                        </label>
                                    <?php endif; ?>
                                </div>
                                <?php if (in_array($currentUser['role'], ['supervisor', 'principal', 'teacher'], true)): ?>
                                    <div class="col-12">
                                        <hr>
                                        <h3 class="h6">Tanda Tangan</h3>
                                        <?php if ($currentUser['role'] === 'supervisor'): ?>
                                            <p class="small text-muted">Tanda tangan dan persetujuan wajib disimpan sebelum Anda mulai mencatat observasi.</p>
                                        <?php endif; ?>
                                        <?php if (!empty($profile['signature_path']) && !empty($profile['signature_consent_at'])): ?>
                                            <div class="signature-preview mb-2">
                                                <img src="user-media.php?user_id=<?= (int) $currentUser['id'] ?>&amp;type=signature" alt="Tanda tangan tersimpan">
                                            </div>
                                            <p class="small text-muted">Tanda tangan ini akan ditampilkan pada laporan yang melibatkan akunmu.</p>
                                            <div class="form-check mb-3">
                                                <input class="form-check-input" type="checkbox" id="remove_signature" name="remove_signature" value="1">
                                                <label class="form-check-label" for="remove_signature">Hapus tanda tangan dan persetujuan penggunaan</label>
                                            </div>
                                        <?php else: ?>
                                            <p class="small text-muted">Belum ada tanda tangan tersimpan.</p>
                                        <?php endif; ?>
                                        <label class="form-label" for="signature">Unggah tanda tangan sendiri (JPG, PNG, atau WebP; maksimal 2 MB)</label>
                                        <input class="form-control" type="file" id="signature" name="signature" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                        <label class="signature-consent-card mt-3">
                                            <input class="signature-consent-checkbox" type="checkbox" id="signature_consent" name="signature_consent" value="1" aria-describedby="signature-consent-help">
                                            <span>
                                                <strong>Saya menyetujui penggunaan tanda tangan ini</strong>
                                                <span class="d-block small mt-1" id="signature-consent-help">Wajib dicentang setiap kali mengunggah atau mengganti tanda tangan.</span>
                                            </span>
                                        </label>
                                        <div class="form-text">Gambar tanda tangan bukan tanda tangan elektronik tersertifikasi.</div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <button class="btn btn-success mt-4" type="submit"><i class="fas fa-floppy-disk me-1" aria-hidden="true"></i>Simpan Perubahan</button>
                        </form>
                    </div>
                </section>
            </div>
        </main>
    </div>
    <script src="assets/js/profile-photo-crop.js?v=profile-photo-crop-20261128"></script>
</body>
</html>
