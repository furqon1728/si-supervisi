<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['principal']);
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/teacher_identity.php';
require_once __DIR__ . '/../../includes/notifications.php';

$flash = $_SESSION['principal_assignment_flash'] ?? null;
unset($_SESSION['principal_assignment_flash']);
$supervisors = $pdo->query(
    "SELECT id, name, username, role
     FROM users
     WHERE role IN ('supervisor', 'principal') AND is_active = 1
     ORDER BY name"
)->fetchAll(PDO::FETCH_ASSOC);
$teachers = $pdo->query(
    "SELECT t.id, t.name, t.identity_type, t.employee_number, t.subject
     FROM teachers t
     LEFT JOIN users u ON u.id = t.user_id
     WHERE t.user_id IS NULL
        OR (u.role = 'teacher' AND u.is_active = 1)
     ORDER BY t.name"
)->fetchAll(PDO::FETCH_ASSOC);
$assignments = $pdo->query(
    "SELECT sta.id, sta.starts_on, sta.ends_on, t.name AS teacher_name,
            t.identity_type, t.employee_number,
            su.name AS supervisor_name, su.role AS supervisor_role
     FROM supervisor_teacher_assignments sta
     JOIN teachers t ON t.id = sta.teacher_id
     JOIN users su ON su.id = sta.supervisor_user_id
     WHERE sta.is_active = 1
       AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
     ORDER BY t.name, su.name"
)->fetchAll(PDO::FETCH_ASSOC);
$unassignedTeacherCount = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM teachers t
     LEFT JOIN users tu ON tu.id = t.user_id
     WHERE (t.user_id IS NULL OR (tu.role = 'teacher' AND tu.is_active = 1))
       AND NOT EXISTS (
         SELECT 1
         FROM supervisor_teacher_assignments sta
         JOIN users su ON su.id = sta.supervisor_user_id
         WHERE sta.teacher_id = t.id
           AND sta.is_active = 1
           AND sta.starts_on <= CURRENT_DATE()
           AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
           AND su.role IN ('supervisor', 'principal')
           AND su.is_active = 1
     )"
)->fetchColumn();
$conflictingTeacherCount = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM (
         SELECT sta.teacher_id
         FROM supervisor_teacher_assignments sta
         JOIN users su ON su.id = sta.supervisor_user_id
         WHERE sta.is_active = 1
           AND sta.starts_on <= CURRENT_DATE()
           AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
           AND su.role IN ('supervisor', 'principal')
           AND su.is_active = 1
         GROUP BY sta.teacher_id
         HAVING COUNT(DISTINCT sta.supervisor_user_id) > 1
     ) AS conflicting_assignments"
)->fetchColumn();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDate = static function ($value): string {
    return (new DateTimeImmutable((string) $value))->format('d/m/Y');
};
$identityTypes = app_teacher_identity_types();
?>
<!doctype html>
<html lang="id">
<head>
    <link rel="icon" type="image/png" href="/public/assets/favicon.png">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Penugasan Supervisor | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body class="dashboard-page">
<div class="wrapper">
    <aside class="sidebar offcanvas-lg offcanvas-start" id="appSidebar" tabindex="-1" aria-labelledby="appSidebarTitle">
        <div class="logo-section text-center">
            <img class="school-logo" src="../assets/images/logo-sekolah.svg" alt="Logo sekolah">
            <h2 id="appSidebarTitle">SI-SUPERVISI</h2><p>Portal Kepala Sekolah</p>
        </div>
        <ul class="menu-list">
            <li><a href="dashboard.php"><i class="fas fa-gauge"></i>Ringkasan</a></li>
            <li class="active"><a href="assignments.php"><i class="fas fa-people-arrows-left-right"></i>Penugasan Supervisor</a></li>
            <li><a href="../dashboard.php"><i class="fas fa-clipboard-check"></i>Supervisi Saya</a></li>
            <?= app_notification_navigation_item($pdo, $currentUser) ?>
            <li><a href="../profile.php"><i class="fas fa-id-card"></i>Profil Saya</a></li>
            <li><a href="../change-password.php"><i class="fas fa-key"></i>Ubah Kata Sandi</a></li>
            <hr>
            <li><form method="post" action="../logout.php"><input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>"><button type="submit"><i class="fas fa-right-from-bracket"></i>Keluar</button></form></li>
        </ul>
    </aside>
    <main class="content dashboard-content">
        <div class="topbar dashboard-topbar">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-light dashboard-menu-toggle d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#appSidebar" aria-controls="appSidebar" aria-label="Buka menu navigasi">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <h1 class="h5 mb-1">Penugasan Supervisor–Guru</h1>
                    <span class="text-muted small">Tentukan penanggung jawab untuk setiap Guru</span>
                </div>
            </div>
            <div class="user-info">
                <?= app_user_avatar($currentUser) ?>
                <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Kepala Sekolah</span></div>
            </div>
        </div>
        <section>
            <?php if (is_array($flash)): ?>
                <div class="alert alert-<?= $escape($flash['type'] ?? 'info') ?>" role="alert"><?= $escape($flash['message'] ?? '') ?></div>
            <?php endif; ?>
            <?php if ($unassignedTeacherCount > 0): ?>
                <div class="alert alert-warning">
                    <?= $unassignedTeacherCount ?> profil Guru belum memiliki penugasan penanggung jawab yang berlaku saat ini. Profil tersebut belum dapat diakses pada halaman supervisi.
                </div>
            <?php endif; ?>
            <?php if ($conflictingTeacherCount > 0): ?>
                <div class="alert alert-danger">
                    <?= $conflictingTeacherCount ?> Guru memiliki lebih dari satu penanggung jawab aktif dari penugasan sebelumnya. Akhiri penugasan yang tidak berlaku sebelum membuat penugasan baru.
                </div>
            <?php endif; ?>
            <?php if ($teachers === [] || $supervisors === []): ?>
                <div class="alert alert-warning">
                    <?php if ($teachers === []): ?>
                        Belum ada profil Guru yang dapat ditugaskan. Profil yang tertaut ke akun Guru nonaktif tidak ditampilkan; aktifkan kembali akunnya jika profil tersebut perlu dipilih.
                    <?php else: ?>
                        Belum ada akun Supervisor atau Kepala Sekolah yang aktif untuk menjadi penanggung jawab.
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <section class="dashboard-panel mb-4">
                    <div class="dashboard-panel-heading">
                        <div>
                            <h2 class="h5 mb-1">Buat penugasan</h2>
                            <p class="text-muted small mb-0">Satu penanggung jawab per Guru pada satu periode.</p>
                        </div>
                    </div>
                    <p class="text-muted">Pilih akun Supervisor atau Kepala Sekolah aktif. Jika memilih diri sendiri, akses supervisi Anda hanya mencakup Guru yang ditugaskan.</p>
                        <form method="post" action="../../actions/principal_assignments.php" class="row g-3">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="create">
                            <div class="col-12 col-md-6 col-lg-4">
                                <label class="form-label" for="teacher_id">Guru</label>
                                <select class="form-select" id="teacher_id" name="teacher_id" required>
                                    <option value="">Pilih guru</option>
                                    <?php foreach ($teachers as $teacher): ?>
                                        <option value="<?= (int) $teacher['id'] ?>"><?= $escape($teacher['name']) ?><?= $teacher['employee_number'] ? ' · ' . $escape($identityTypes[$teacher['identity_type']] ?? $teacher['identity_type']) . ' ' . $escape($teacher['employee_number']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-md-6 col-lg-4">
                                <label class="form-label" for="supervisor_user_id">Penanggung jawab supervisi</label>
                                <select class="form-select" id="supervisor_user_id" name="supervisor_user_id" required>
                                    <option value="">Pilih Supervisor atau Kepala Sekolah</option>
                                    <?php foreach ($supervisors as $supervisor): ?>
                                        <option value="<?= (int) $supervisor['id'] ?>"><?= $escape($supervisor['name']) ?> (<?= $escape($supervisor['username']) ?>) · <?= $supervisor['role'] === 'principal' ? 'Kepala Sekolah' : 'Supervisor' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-md-6 col-lg-2"><label class="form-label" for="starts_on">Mulai</label><input class="form-control" type="date" id="starts_on" name="starts_on" value="<?= $escape($today) ?>" required></div>
                            <div class="col-12 col-md-6 col-lg-2"><label class="form-label" for="ends_on">Berakhir (opsional)</label><input class="form-control" type="date" id="ends_on" name="ends_on"></div>
                            <div class="col-12"><button class="btn btn-primary" type="submit">Simpan penugasan</button></div>
                        </form>
                </section>
            <?php endif; ?>
            <section class="dashboard-panel dashboard-recent-panel">
                <div class="dashboard-panel-heading">
                    <div>
                        <h2 class="h5 mb-1">Penugasan berjalan dan akan datang</h2>
                        <p class="text-muted small mb-0">Kosongkan tanggal akhir untuk penugasan tanpa batas; gunakan tombol Akhiri untuk menutup penugasan sekarang.</p>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle dashboard-table mb-0">
                        <thead><tr><th>Guru</th><th>Penanggung jawab</th><th>Periode</th><th>Aksi</th></tr></thead>
                        <tbody>
                        <?php foreach ($assignments as $assignment): ?>
                            <tr>
                                <td><?= $escape($assignment['teacher_name']) ?><?= $assignment['employee_number'] ? '<br><small class="text-muted">' . $escape($identityTypes[$assignment['identity_type']] ?? $assignment['identity_type']) . ' ' . $escape($assignment['employee_number']) . '</small>' : '' ?></td>
                                <td>
                                    <?= $escape($assignment['supervisor_name']) ?>
                                    <span class="badge text-bg-light"><?= $assignment['supervisor_role'] === 'principal' ? 'Kepala Sekolah' : 'Supervisor' ?></span>
                                </td>
                                <td><?= $escape($formatDate($assignment['starts_on'])) ?> – <?= $escape($assignment['ends_on'] !== null ? $formatDate($assignment['ends_on']) : 'Tanpa batas akhir') ?></td>
                                <td>
                                    <form method="post" action="../../actions/principal_assignments.php" class="d-flex gap-2 mb-2">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update_end_date">
                                        <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                                        <input class="form-control form-control-sm" type="date" name="ends_on" min="<?= $escape(max($today, (string) $assignment['starts_on'])) ?>" value="<?= $escape($assignment['ends_on'] ?? '') ?>" aria-label="Tanggal akhir penugasan">
                                        <button class="btn btn-sm btn-outline-primary" type="submit">Simpan akhir</button>
                                    </form>
                                    <form method="post" action="../../actions/principal_assignments.php" onsubmit="return confirm('Akhiri penugasan ini?');">
                                        <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                                        <input type="hidden" name="action" value="deactivate">
                                        <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Akhiri</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($assignments === []): ?>
                            <tr><td colspan="4" class="text-center text-muted">Belum ada penugasan aktif.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <p class="text-muted small mt-3 mb-0">Guru tanpa penugasan belum dapat diakses melalui halaman supervisi. Untuk pergantian, akhiri periode lama sebelum penugasan baru dimulai.</p>
        </section>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
</body>
</html>
