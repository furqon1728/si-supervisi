<?php
require_once __DIR__ . '/../../includes/auth.php';
$currentUser = app_require_roles(['admin']);
require_once __DIR__ . '/../../includes/db.php';

$eventLabels = [
    'auth.login' => 'Login',
    'backup.created' => 'Backup dibuat',
    'account.created' => 'Akun dibuat',
    'account.updated' => 'Akun diperbarui',
    'account.password_reset' => 'Password direset',
    'account.deleted' => 'Akun dihapus',
    'profile.updated' => 'Profil diperbarui',
    'teacher.created' => 'Data guru ditambahkan',
    'teacher.updated' => 'Data guru diperbarui',
    'teacher.imported' => 'Data guru diimpor',
    'teacher.accounts_linked' => 'Akun guru ditautkan',
    'schedule.requested' => 'Jadwal diajukan',
    'schedule.created' => 'Jadwal dibuat',
    'schedule.identity_updated' => 'Identitas jadwal diperbarui',
    'schedule.approved' => 'Jadwal disetujui',
    'schedule.rejected' => 'Jadwal ditolak',
    'document.uploaded' => 'Dokumen diunggah',
    'document.reviewed' => 'Dokumen ditinjau',
    'document.deleted' => 'Dokumen dihapus',
    'observation.created' => 'Observasi dicatat',
    'observation.updated' => 'Observasi diperbarui',
    'indicator.created' => 'Indikator ditambahkan',
    'indicator.updated' => 'Indikator diperbarui',
    'indicator.toggled' => 'Status indikator diubah',
    'school.settings_updated' => 'Data sekolah diperbarui',
];
$search = $_GET['q'] ?? '';
$search = is_string($search) ? trim($search) : '';
$search = function_exists('mb_substr')
    ? mb_substr($search, 0, 100, 'UTF-8')
    : substr($search, 0, 100);
$eventFilter = $_GET['event'] ?? '';
$eventFilter = is_string($eventFilter) && isset($eventLabels[$eventFilter]) ? $eventFilter : '';
$pageSize = 50;
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $requestedPage === false ? 1 : $requestedPage;
$conditions = [];
$parameters = [];
if ($search !== '') {
    $conditions[] = '(actor_name LIKE :actor_name OR actor_username LIKE :actor_username OR summary LIKE :summary OR entity_type LIKE :entity_type)';
    $term = '%' . $search . '%';
    $parameters['actor_name'] = $term;
    $parameters['actor_username'] = $term;
    $parameters['summary'] = $term;
    $parameters['entity_type'] = $term;
}
if ($eventFilter !== '') {
    $conditions[] = 'event_type = :event_type';
    $parameters['event_type'] = $eventFilter;
}
$whereSql = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
$countStatement = $pdo->prepare('SELECT COUNT(*) FROM audit_logs' . $whereSql);
$countStatement->execute($parameters);
$totalEvents = (int) $countStatement->fetchColumn();
$totalPages = max(1, (int) ceil($totalEvents / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;
$eventsStatement = $pdo->prepare(
    'SELECT id, actor_name, actor_username, actor_role, event_type, entity_type, entity_id, summary, created_at
     FROM audit_logs' . $whereSql . '
     ORDER BY created_at DESC, id DESC
     LIMIT ' . $pageSize . ' OFFSET ' . $offset
);
$eventsStatement->execute($parameters);
$events = $eventsStatement->fetchAll(PDO::FETCH_ASSOC);
$roleLabels = [
    'admin' => 'Admin',
    'principal' => 'Kepala Sekolah',
    'supervisor' => 'Supervisor',
    'teacher' => 'Guru',
];
$entityLabels = [
    'user' => 'Akun',
    'profile' => 'Profil',
    'teacher' => 'Guru',
    'schedule' => 'Jadwal',
    'document' => 'Dokumen',
    'assignment' => 'Penugasan',
    'observation' => 'Observasi',
    'indicator' => 'Indikator',
    'school_settings' => 'Data sekolah',
    'teacher_import' => 'Impor data guru',
    'teacher_account_linking' => 'Penautan akun guru',
    'backup' => 'Backup',
    'session' => 'Sesi',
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
    <title>Riwayat Aktivitas | SI-SUPERVISI</title>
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
                <li class="active"><a href="activity-log.php"><i class="fas fa-clock-rotate-left"></i>Riwayat Aktivitas</a></li>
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
                    <h1 class="h4 mb-0">Riwayat Aktivitas</h1>
                    <span class="text-muted">Catatan perubahan penting yang dilakukan pengguna.</span>
                </div>
                <div class="user-info">
                    <?= app_user_avatar($currentUser) ?>
                    <div><strong><?= $escape($currentUser['name']) ?></strong><br><span>Administrator Sistem</span></div>
                </div>
            </div>

            <section class="panel-card mt-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <h2 class="h5 mb-1">Catatan aktivitas</h2>
                        <span class="text-muted"><?= $totalEvents ?> aktivitas ditemukan</span>
                    </div>
                    <form class="d-flex flex-wrap gap-2" method="get" action="activity-log.php">
                        <input class="form-control" type="search" name="q" placeholder="Cari pengguna atau keterangan" aria-label="Cari riwayat aktivitas" value="<?= $escape($search) ?>">
                        <select class="form-select" name="event" aria-label="Filter jenis aktivitas">
                            <option value="">Semua aktivitas</option>
                            <?php foreach ($eventLabels as $eventType => $label): ?>
                                <option value="<?= $escape($eventType) ?>" <?= $eventFilter === $eventType ? 'selected' : '' ?>>
                                    <?= $escape($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-outline-success" type="submit">Filter</button>
                        <?php if ($search !== '' || $eventFilter !== ''): ?>
                            <a class="btn btn-outline-secondary" href="activity-log.php">Reset</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>Waktu</th>
                                <th>Pengguna</th>
                                <th>Aktivitas</th>
                                <th>Objek</th>
                                <th>Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($events === []): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">
                                        <?= $totalEvents === 0 ? 'Belum ada aktivitas yang cocok.' : 'Tidak ada aktivitas pada halaman ini.' ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($events as $event): ?>
                                    <tr>
                                        <td class="text-nowrap"><?= $escape($event['created_at']) ?></td>
                                        <td>
                                            <strong><?= $escape($event['actor_name']) ?></strong>
                                            <?php if ($event['actor_username'] !== ''): ?>
                                                <br><small class="text-muted"><?= $escape($event['actor_username']) ?></small>
                                            <?php endif; ?>
                                            <br><small class="text-muted"><?= $escape($roleLabels[$event['actor_role']] ?? $event['actor_role']) ?></small>
                                        </td>
                                        <td><?= $escape($eventLabels[$event['event_type']] ?? $event['event_type']) ?></td>
                                        <td>
                                            <?= $escape($entityLabels[$event['entity_type']] ?? $event['entity_type']) ?>
                                            <?= $event['entity_id'] !== null ? '#' . (int) $event['entity_id'] : '' ?>
                                        </td>
                                        <td><?= $escape($event['summary']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="mt-3" aria-label="Halaman riwayat aktivitas">
                        <ul class="pagination pagination-sm justify-content-end mb-0">
                            <?php $previousUrl = 'activity-log.php?' . http_build_query(['q' => $search, 'event' => $eventFilter, 'page' => max(1, $page - 1)]); ?>
                            <li class="page-item <?= $page === 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $escape($previousUrl) ?>" aria-label="Halaman sebelumnya">Sebelumnya</a>
                            </li>
                            <li class="page-item disabled"><span class="page-link">Halaman <?= $page ?> dari <?= $totalPages ?></span></li>
                            <?php $nextUrl = 'activity-log.php?' . http_build_query(['q' => $search, 'event' => $eventFilter, 'page' => min($totalPages, $page + 1)]); ?>
                            <li class="page-item <?= $page === $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $escape($nextUrl) ?>" aria-label="Halaman berikutnya">Berikutnya</a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
                <p class="form-text mt-3 mb-0">Log baru tercatat sejak fitur ini dipasang. Password, isi catatan observasi, dan isi dokumen tidak disimpan dalam log.</p>
            </section>
        </main>
    </div>
</body>
</html>
