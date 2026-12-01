<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor', 'principal']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/teacher_identity.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/supervisor_assignments.php';

$search = $_GET['q'] ?? '';
$search = is_string($search) ? trim($search) : '';
$flash = $_SESSION['guru_flash'] ?? null;
unset($_SESSION['guru_flash']);

$teacherToEdit = null;
$editId = $_GET['edit'] ?? null;
if ($editId !== null) {
    $editId = filter_var($editId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId === false) {
        http_response_code(400);
        exit('ID guru tidak valid.');
    }

    $statement = $pdo->prepare(
        'SELECT id, user_id, name, identity_type, employee_number, subject, email, phone
         FROM teachers
         WHERE id = :id
           AND ' . app_supervisor_teacher_scope_sql('teachers', 'edit_supervisor_id') . '
         LIMIT 1'
    );
    $statement->execute([
        'id' => $editId,
        'edit_supervisor_id' => (int) $currentUser['id'],
    ]);
    $teacherToEdit = $statement->fetch(PDO::FETCH_ASSOC);
    if ($teacherToEdit === false) {
        http_response_code(404);
        exit('Data guru tidak ditemukan.');
    }
}

$availableTeacherAccounts = [];
if ($teacherToEdit !== null) {
    $accountStatement = $pdo->prepare(
        "SELECT u.id, u.name, u.username
         FROM users u
         WHERE u.role = 'teacher'
           AND (
               u.id = :linked_user_id
               OR (
                   u.is_active = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM teachers linked_teacher
                       WHERE linked_teacher.user_id = u.id
                   )
               )
           )
         ORDER BY u.name ASC"
    );
    $accountStatement->execute([
        'linked_user_id' => $teacherToEdit['user_id'] ?? 0,
    ]);
    $availableTeacherAccounts = $accountStatement->fetchAll(PDO::FETCH_ASSOC);
}

$search = function_exists('mb_substr')
    ? mb_substr($search, 0, 100, 'UTF-8')
    : substr($search, 0, 100);
$pageSize = 25;
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $requestedPage === false ? 1 : $requestedPage;
$whereSql = ' WHERE ' . app_supervisor_teacher_scope_sql('t');
$parameters = ['assignment_supervisor_id' => (int) $currentUser['id']];
if ($search !== '') {
    $whereSql .= ' AND (t.name LIKE :name
          OR t.employee_number LIKE :employee_number
          OR t.subject LIKE :subject
          OR t.email LIKE :email
          OR t.phone LIKE :phone
          OR u.username LIKE :username)';
    $term = '%' . $search . '%';
    $parameters = array_merge($parameters, [
        'name' => $term,
        'employee_number' => $term,
        'subject' => $term,
        'email' => $term,
        'phone' => $term,
        'username' => $term,
    ]);
}
$countStatement = $pdo->prepare(
    'SELECT COUNT(*)
     FROM teachers t
     LEFT JOIN users u ON u.id = t.user_id' . $whereSql
);
$countStatement->execute($parameters);
$totalTeachers = (int) $countStatement->fetchColumn();
$totalPages = max(1, (int) ceil($totalTeachers / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;
$statement = $pdo->prepare(
    'SELECT t.id, t.name, t.identity_type, t.employee_number, t.subject, t.email, t.phone,
            u.username AS account_username
     FROM teachers t
     LEFT JOIN users u ON u.id = t.user_id' . $whereSql . '
     ORDER BY t.name ASC
     LIMIT ' . $pageSize . ' OFFSET ' . $offset
);
$statement->execute($parameters);
$teachers = $statement->fetchAll(PDO::FETCH_ASSOC);
$editingId = $teacherToEdit['id'] ?? ($flash['edit_id'] ?? null);
$formValues = $flash['old'] ?? $teacherToEdit ?? [];
$roleLabels = [
    'admin' => 'Administrator',
    'supervisor' => 'Supervisor',
    'principal' => 'Kepala Sekolah · Supervisor',
];
$identityTypes = app_teacher_identity_types();
$roleLabel = $roleLabels[$currentUser['role']] ?? 'Pengguna';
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
    <title>Data Guru | SI-SUPERVISI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet" integrity="sha512-z3gLpd7yknf1YoNbCzqRKc4qyor8gaKU1qmn+CShxbuBusANI9QpRohGBreCFkKxLhei6S9CQXFEbbKuqLg0DA==" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="assets/css/style.css?v=search-stability-20261128">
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
                <li class="active"><a href="guru.php"><i class="fas fa-users"></i>Data Guru</a></li>
                <?php if ($currentUser['role'] === 'supervisor'): ?>
                    <li><a href="import-teachers.php"><i class="fas fa-file-import"></i>Impor CSV Guru</a></li>
                <?php endif; ?>
                <li><a href="link-teacher-accounts.php"><i class="fas fa-link"></i>Tautkan Akun Guru</a></li>
                <li><a href="schedules.php"><i class="fas fa-calendar-check"></i>Jadwal Supervisi</a></li>
                <li><a href="observations.php"><i class="fas fa-clipboard-check"></i>Observasi &amp; Penilaian</a></li>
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
                    <h1 class="h4 mb-0">Data Guru</h1>
                    <span class="text-muted"><?= $currentUser['role'] === 'principal' ? 'Kelola profil Guru yang ditugaskan kepada Anda.' : 'Kelola direktori guru dan tautkan akun portal bila tersedia.' ?></span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div>
                        <strong><?= $escape($currentUser['name']) ?></strong>
                        <br>
                        <span><?= $escape($roleLabel) ?></span>
                    </div>
                </div>
            </div>

            <?php if (is_array($flash) && isset($flash['message'], $flash['type'])): ?>
                <div class="alert alert-<?= $escape($flash['type']) ?> mt-4" role="status">
                    <?= $escape($flash['message']) ?>
                </div>
            <?php endif; ?>

            <div class="row g-4 mt-1">
                <?php if ($currentUser['role'] === 'principal' && $editingId === null): ?>
                    <section class="col-lg-4">
                        <div class="panel-card h-100">
                            <span class="dashboard-action-icon"><i class="fas fa-user-plus" aria-hidden="true"></i></span>
                            <h2 class="h5 mb-2">Penambahan profil Guru</h2>
                            <p class="text-muted">Profil Guru baru ditambahkan atau diimpor oleh Supervisor. Setelah profil tersedia, tetapkan penanggung jawabnya di halaman Penugasan Supervisor.</p>
                            <a class="btn btn-outline-primary" href="principal/assignments.php">Buka Penugasan Supervisor</a>
                        </div>
                    </section>
                <?php else: ?>
                    <section class="col-lg-4">
                    <div class="panel-card">
                        <h2 class="h5 mb-3">
                            <?= $editingId !== null ? 'Ubah Data Guru' : 'Tambah Guru' ?>
                        </h2>
                        <form method="post" action="../actions/guru.php">
                            <input type="hidden" name="csrf_token" value="<?= $escape(app_csrf_token()) ?>">
                            <input type="hidden" name="action" value="<?= $editingId !== null ? 'update' : 'create' ?>">
                            <?php if ($editingId !== null): ?>
                                <input type="hidden" name="id" value="<?= $escape($editingId) ?>">
                            <?php endif; ?>

                            <div class="mb-3">
                                <label class="form-label" for="name">Nama lengkap <span class="text-danger">*</span></label>
                                <input class="form-control" id="name" name="name" maxlength="150" required value="<?= $escape($formValues['name'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="identity_type">Jenis identitas <span class="text-danger">*</span></label>
                                <select class="form-select" id="identity_type" name="identity_type" required>
                                    <option value="">Pilih jenis identitas</option>
                                    <?php foreach ($identityTypes as $identityType => $identityLabel): ?>
                                        <option value="<?= $escape($identityType) ?>" <?= ($formValues['identity_type'] ?? '') === $identityType ? 'selected' : '' ?>><?= $escape($identityLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="employee_number">Nomor identitas <span class="text-danger">*</span></label>
                                <input class="form-control" id="employee_number" name="employee_number" maxlength="50" value="<?= $escape($formValues['employee_number'] ?? '') ?>" required>
                                <div class="form-text">NIP harus 18 digit; NUPTK harus 16 digit. Nomor identitas harus unik di seluruh profil Guru.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="subject">Mata pelajaran</label>
                                <input class="form-control" id="subject" name="subject" maxlength="150" value="<?= $escape($formValues['subject'] ?? '') ?>">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="email">Email</label>
                                <input class="form-control" type="email" id="email" name="email" maxlength="254" value="<?= $escape($formValues['email'] ?? '') ?>">
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="phone">Nomor telepon</label>
                                <input class="form-control" type="tel" id="phone" name="phone" maxlength="30" value="<?= $escape($formValues['phone'] ?? '') ?>">
                            </div>
                            <?php if ($editingId !== null): ?>
                                <div class="mb-4">
                                    <?php if ($availableTeacherAccounts !== []): ?>
                                        <label class="form-label" for="user_id">Tautkan akun portal (opsional)</label>
                                        <select class="form-select" id="user_id" name="user_id">
                                            <option value="">Tidak ditautkan</option>
                                            <?php foreach ($availableTeacherAccounts as $account): ?>
                                                <option value="<?= (int) $account['id'] ?>" <?= (string) ($formValues['user_id'] ?? '') === (string) $account['id'] ? 'selected' : '' ?>>
                                                    <?= $escape($account['name']) ?> (<?= $escape($account['username']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="form-text">Pilih akun guru aktif yang memang milik guru ini. Jika tidak ada akun yang cocok, biarkan tidak ditautkan.</div>
                                    <?php else: ?>
                                        <span class="form-label d-block">Akun portal</span>
                                        <p class="form-text mb-0">Belum ada akun Guru yang tersedia untuk ditautkan. Admin dapat membuat akun melalui Kelola Pengguna.</p>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <button class="btn btn-success" type="submit">
                                <?= $editingId !== null ? 'Simpan Perubahan' : 'Simpan Guru' ?>
                            </button>
                            <?php if ($editingId !== null): ?>
                                <a class="btn btn-outline-secondary" href="guru.php">Batal</a>
                            <?php endif; ?>
                        </form>
                    </div>
                    </section>
                <?php endif; ?>

                <section class="col-lg-8">
                    <div class="panel-card" data-search-panel="teachers">
                        <div class="mb-3">
                            <h2 class="h5 mb-1">Daftar Guru</h2>
                            <span class="text-muted" data-search-count aria-live="polite"><?= $totalTeachers ?> guru ditemukan</span>
                            <span class="small text-muted ms-2" data-search-status role="status" aria-live="polite"></span>
                        </div>
                        <form class="d-flex flex-wrap gap-2 mb-3" method="get" action="guru.php" data-search-form>
                            <input
                                class="form-control"
                                type="search"
                                name="q"
                                placeholder="Cari nama, nomor identitas, mapel, atau akun"
                                aria-label="Cari guru berdasarkan nama, nomor identitas, mata pelajaran, kontak, atau akun"
                                value="<?= $escape($search) ?>"
                                data-debounce-search
                            >
                            <button class="btn btn-outline-success" type="submit">Cari</button>
                            <a class="btn btn-outline-secondary <?= $search === '' ? 'd-none' : '' ?>" href="guru.php" data-search-reset>Reset</a>
                        </form>
                        <div class="search-results" data-search-results="teachers">
                            <div class="table-responsive">
                                <table class="table align-middle">
                                    <thead>
                                        <tr>
                                            <th>Nama</th>
                                            <th>Jenis / Nomor Identitas</th>
                                            <th>Mata Pelajaran</th>
                                            <th>Kontak</th>
                                            <th>Akun Portal</th>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($teachers === []): ?>
                                            <tr>
                                                <td colspan="6" class="text-center text-muted py-4">
                                                    <?= $search !== '' ? 'Guru tidak ditemukan.' : 'Belum ada data guru.' ?>
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($teachers as $teacher): ?>
                                                <tr>
                                                    <td><?= $escape($teacher['name']) ?></td>
                                                    <td><?= $escape($identityTypes[$teacher['identity_type']] ?? $teacher['identity_type']) ?> · <?= $escape($teacher['employee_number'] ?? '-') ?></td>
                                                    <td><?= $escape($teacher['subject'] ?? '-') ?></td>
                                                    <td>
                                                        <?= $escape($teacher['email'] ?? '-') ?>
                                                        <?php if (!empty($teacher['phone'])): ?>
                                                            <br><small class="text-muted"><?= $escape($teacher['phone']) ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= $escape($teacher['account_username'] ?? 'Belum ada akun portal') ?></td>
                                                    <td>
                                                        <a class="btn btn-sm btn-outline-success" href="guru.php?edit=<?= $escape($teacher['id']) ?>">
                                                            Ubah
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($totalPages > 1): ?>
                                <nav class="mt-3" aria-label="Halaman daftar guru">
                                    <ul class="pagination pagination-sm justify-content-end mb-0">
                                        <?php $previousUrl = 'guru.php?' . http_build_query(['q' => $search, 'page' => max(1, $page - 1)]); ?>
                                        <li class="page-item <?= $page === 1 ? 'disabled' : '' ?>">
                                            <a class="page-link" href="<?= $escape($previousUrl) ?>" aria-label="Halaman sebelumnya" data-search-page>Sebelumnya</a>
                                        </li>
                                        <li class="page-item disabled">
                                            <span class="page-link">Halaman <?= $page ?> dari <?= $totalPages ?></span>
                                        </li>
                                        <?php $nextUrl = 'guru.php?' . http_build_query(['q' => $search, 'page' => min($totalPages, $page + 1)]); ?>
                                        <li class="page-item <?= $page === $totalPages ? 'disabled' : '' ?>">
                                            <a class="page-link" href="<?= $escape($nextUrl) ?>" aria-label="Halaman berikutnya" data-search-page>Berikutnya</a>
                                        </li>
                                    </ul>
                                </nav>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            </div>
        </main>
    </div>
    <script src="assets/js/list-search.js?v=search-stability-20261128" defer></script>
</body>
</html>
