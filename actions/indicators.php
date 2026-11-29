<?php
require_once __DIR__ . '/../includes/auth.php';
$currentUser = app_require_roles(['supervisor']);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_log.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

if (!app_verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$action = $_POST['action'] ?? '';
$flash = static function (string $type, string $message): void {
    $_SESSION['indicator_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ../public/indicators.php');
    exit;
};

if ($action === 'toggle') {
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || $id === null) {
        http_response_code(400);
        exit('ID indikator tidak valid.');
    }

    $currentStatement = $pdo->prepare(
        'SELECT code, is_active, max_score FROM indicators WHERE id = :id LIMIT 1'
    );
    $currentStatement->execute(['id' => $id]);
    $current = $currentStatement->fetch(PDO::FETCH_ASSOC);
    if ($current === false) {
        http_response_code(404);
        exit('Indikator tidak ditemukan.');
    }
    if (preg_match('/\A(?:A-[123][a-e]|B-[4-7][a-e])\z/', $current['code'])) {
        $flash('danger', '35 butir utama instrumen studi kasus harus tetap aktif agar rumus penilaian tetap konsisten.');
    }
    if ((int) $current['is_active'] === 0 && (float) $current['max_score'] !== 4.0) {
        $flash('danger', 'Butir aktif harus menggunakan skala 1–4. Butir arsip lama tidak dapat diaktifkan kembali.');
    }

    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'UPDATE indicators
         SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END
         WHERE id = :id'
    );
    $statement->execute(['id' => $id]);
    $newStatus = (int) $current['is_active'] === 1 ? 'dinonaktifkan' : 'diaktifkan';
    app_write_audit_log(
        $pdo,
        $currentUser,
        'indicator.toggled',
        'indicator',
        (int) $id,
        'Indikator ' . $current['code'] . ' ' . $newStatus . '.'
    );
    $pdo->commit();
    $flash('success', 'Status indikator berhasil diperbarui.');
}

if (!in_array($action, ['create', 'update'], true)) {
    http_response_code(400);
    exit('Aksi indikator tidak valid.');
}

$id = null;
if ($action === 'update') {
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || $id === null) {
        http_response_code(400);
        exit('ID indikator tidak valid.');
    }
    $id = (int) $id;
}

$code = $_POST['code'] ?? null;
$name = $_POST['name'] ?? null;
$description = $_POST['description'] ?? '';
$maxScore = $_POST['max_score'] ?? null;
$sortOrder = $action === 'create'
    ? null
    : filter_var($_POST['sort_order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);

if (!is_string($code) || !is_string($name) || !is_string($description) || !is_string($maxScore)) {
    $flash('danger', 'Data formulir tidak valid.');
}

$code = trim($code);
$name = trim($name);
$description = trim($description);
if (!preg_match('/\A[A-Za-z0-9._-]{2,50}\z/', $code)) {
    $flash('danger', 'Kode harus 2-50 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.');
}
$textLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};
if ($name === '' || $textLength($name) > 200) {
    $flash('danger', 'Nama indikator wajib diisi dan maksimal 200 karakter.');
}
if ($textLength($description) > 5000) {
    $flash('danger', 'Deskripsi indikator maksimal 5000 karakter.');
}
if (!preg_match('/\A\d{1,4}(?:\.\d{1,2})?\z/', $maxScore)) {
    $flash('danger', 'Skor maksimum harus berupa angka positif dengan maksimal dua angka desimal.');
}
$maxScoreValue = (float) $maxScore;
if ($maxScoreValue !== 4.0) {
    $flash('danger', 'Skor maksimum instrumen harus 4.');
}
if ($action === 'update' && $sortOrder === false) {
    $flash('danger', 'Urutan indikator tidak valid.');
}

if ($action === 'update') {
    $currentStatement = $pdo->prepare('SELECT code FROM indicators WHERE id = :id LIMIT 1');
    $currentStatement->execute(['id' => $id]);
    $currentCode = $currentStatement->fetchColumn();
    if ($currentCode === false) {
        http_response_code(404);
        exit('Indikator tidak ditemukan.');
    }
    if (
        preg_match('/\A(?:A-[123][a-e]|B-[4-7][a-e])\z/', (string) $currentCode)
        && $code !== $currentCode
    ) {
        $flash('danger', 'Kode 35 butir studi kasus tidak dapat diubah agar laporan tetap mengenali instrumen.');
    }

    $usageStatement = $pdo->prepare(
        'SELECT COUNT(*) FROM observation_scores WHERE indicator_id = :id'
    );
    $usageStatement->execute(['id' => $id]);
    if ((int) $usageStatement->fetchColumn() > 0) {
        $flash('danger', 'Indikator sudah dipakai pada observasi dan dikunci agar riwayat nilainya tidak berubah.');
    }
}

if ($action === 'create') {
    $duplicateStatement = $pdo->prepare(
        'SELECT id FROM indicators WHERE code = :code LIMIT 1'
    );
    $duplicateStatement->execute(['code' => $code]);
} else {
    $duplicateStatement = $pdo->prepare(
        'SELECT id FROM indicators WHERE code = :code AND id <> :id LIMIT 1'
    );
    $duplicateStatement->execute([
        'code' => $code,
        'id' => $id,
    ]);
}
if ($duplicateStatement->fetchColumn() !== false) {
    $flash('danger', 'Kode indikator tersebut sudah digunakan.');
}

if ($action === 'create') {
    $sortOrder = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM indicators')->fetchColumn();
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'INSERT INTO indicators (code, name, description, max_score, sort_order, is_active)
         VALUES (:code, :name, :description, :max_score, :sort_order, 1)'
    );
    $statement->execute([
        'code' => $code,
        'name' => $name,
        'description' => $description !== '' ? $description : null,
        'max_score' => number_format($maxScoreValue, 2, '.', ''),
        'sort_order' => $sortOrder,
    ]);
    $indicatorId = (int) $pdo->lastInsertId();
    app_write_audit_log(
        $pdo,
        $currentUser,
        'indicator.created',
        'indicator',
        $indicatorId,
        'Indikator ' . $code . ' ditambahkan.'
    );
    $pdo->commit();
    $flash('success', 'Indikator berhasil ditambahkan.');
}

$pdo->beginTransaction();
$statement = $pdo->prepare(
    'UPDATE indicators
     SET code = :code,
         name = :name,
         description = :description,
         max_score = :max_score,
         sort_order = :sort_order
     WHERE id = :id'
);
$statement->execute([
    'code' => $code,
    'name' => $name,
    'description' => $description !== '' ? $description : null,
    'max_score' => number_format($maxScoreValue, 2, '.', ''),
    'sort_order' => $sortOrder,
    'id' => $id,
]);
if ($statement->rowCount() === 0) {
    $existsStatement = $pdo->prepare('SELECT id FROM indicators WHERE id = :id');
    $existsStatement->execute(['id' => $id]);
    if ($existsStatement->fetchColumn() === false) {
        $pdo->rollBack();
        http_response_code(404);
        exit('Indikator tidak ditemukan.');
    }
} else {
    app_write_audit_log(
        $pdo,
        $currentUser,
        'indicator.updated',
        'indicator',
        (int) $id,
        'Indikator ' . $code . ' diperbarui.'
    );
}
$pdo->commit();
$flash('success', 'Indikator berhasil diperbarui.');
