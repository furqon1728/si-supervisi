<?php

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/teacher_identity.php';

function app_teacher_csv_text_length(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

function app_parse_teacher_csv(PDO $pdo, string $filePath): array
{
    $fileSize = filesize($filePath);
    if ($fileSize === false || $fileSize < 1 || $fileSize > 2 * 1024 * 1024) {
        return [
            'rows' => [],
            'errors' => [['row' => 1, 'message' => 'Ukuran file harus lebih dari 0 dan maksimal 2 MB.']],
        ];
    }

    $stream = fopen($filePath, 'rb');
    if ($stream === false) {
        throw new RuntimeException('File CSV tidak dapat dibaca.');
    }

    try {
        $firstLine = fgets($stream);
        if ($firstLine === false) {
            return [
                'rows' => [],
                'errors' => [['row' => 1, 'message' => 'File CSV kosong.']],
            ];
        }
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($stream);
        $header = fgetcsv($stream, 0, $delimiter, '"', '');
        if (!is_array($header)) {
            return [
                'rows' => [],
                'errors' => [['row' => 1, 'message' => 'Header CSV tidak dapat dibaca.']],
            ];
        }
        if (isset($header[0]) && strncmp((string) $header[0], "\xEF\xBB\xBF", 3) === 0) {
            $header[0] = substr((string) $header[0], 3);
        }

        $headerAliases = [
            'nama' => 'name',
            'name' => 'name',
            'jenis_identitas' => 'identity_type',
            'identity_type' => 'identity_type',
            'nip' => 'employee_number',
            'nomor_identitas' => 'employee_number',
            'nomor_id' => 'employee_number',
            'employee_number' => 'employee_number',
            'mata_pelajaran' => 'subject',
            'subject' => 'subject',
            'email' => 'email',
            'telepon' => 'phone',
            'nomor_telepon' => 'phone',
            'phone' => 'phone',
            'username' => 'username',
        ];
        $columnMap = [];
        $headerErrors = [];
        $legacyNipHeader = false;
        foreach ($header as $index => $headerValue) {
            if (!is_string($headerValue) || preg_match('//u', $headerValue) !== 1) {
                $headerErrors[] = ['row' => 1, 'message' => 'Header harus menggunakan teks UTF-8 yang valid.'];
                break;
            }
            $normalizedHeader = strtolower(trim($headerValue));
            $normalizedHeader = preg_replace('/[\s\-\/]+/', '_', $normalizedHeader);
            $normalizedHeader = trim((string) $normalizedHeader, '_');
            if ($normalizedHeader === 'nip') {
                $legacyNipHeader = true;
            }
            if (!isset($headerAliases[$normalizedHeader])) {
                $headerErrors[] = ['row' => 1, 'message' => 'Kolom "' . $normalizedHeader . '" tidak dikenal. Gunakan template CSV.'];
                continue;
            }
            $columnName = $headerAliases[$normalizedHeader];
            if (in_array($columnName, $columnMap, true)) {
                $headerErrors[] = ['row' => 1, 'message' => 'Header CSV memiliki kolom yang berulang.'];
                continue;
            }
            $columnMap[$index] = $columnName;
        }

        $requiredColumns = ['name', 'employee_number', 'subject', 'email', 'phone'];
        $mappedColumns = array_values($columnMap);
        foreach ($requiredColumns as $requiredColumn) {
            if (!in_array($requiredColumn, $mappedColumns, true)) {
                $headerErrors[] = ['row' => 1, 'message' => 'Kolom wajib tidak lengkap. Unduh dan gunakan template CSV.'];
                break;
            }
        }
        $hasIdentityTypeColumn = in_array('identity_type', $mappedColumns, true);
        if (!$hasIdentityTypeColumn && !$legacyNipHeader) {
            $headerErrors[] = ['row' => 1, 'message' => 'Kolom jenis_identitas wajib diisi. Gunakan template CSV terbaru.'];
        }

        $requiredHeaderCount = count($requiredColumns) + ($hasIdentityTypeColumn ? 1 : 0);
        if (count($header) < $requiredHeaderCount || count($header) > $requiredHeaderCount + 1) {
            $headerErrors[] = ['row' => 1, 'message' => 'CSV harus memiliki kolom wajib sesuai template dan maksimal satu kolom username opsional.'];
        }
        if ($headerErrors !== []) {
            return ['rows' => [], 'errors' => $headerErrors];
        }

        $rows = [];
        $errors = [];
        $seenIdentityNumbers = [];
        $seenUsernames = [];
        $seenAccountIds = [];
        $duplicateStatement = $pdo->prepare(
            'SELECT id
             FROM teachers
             WHERE employee_number = :employee_number
             LIMIT 1'
        );
        $accountStatement = $pdo->prepare(
            "SELECT id, name, username, role, is_active
             FROM users
             WHERE username = :username
             LIMIT 1"
        );
        $linkedAccountStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
        );
        $csvRowNumber = 1;
        $dataRowCount = 0;
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $csvRowNumber++;
            $values = array_map(
                static fn ($value): string => is_string($value) ? trim($value) : '',
                $record
            );
            if (count(array_filter($values, static fn (string $value): bool => $value !== '')) === 0) {
                continue;
            }

            $dataRowCount++;
            if ($dataRowCount > 500) {
                $errors[] = ['row' => $csvRowNumber, 'message' => 'Impor dibatasi maksimal 500 baris data.'];
                break;
            }
            if (count($record) !== count($columnMap)) {
                $errors[] = ['row' => $csvRowNumber, 'message' => 'Jumlah kolom tidak sesuai dengan header CSV.'];
                continue;
            }

            $row = [
                'name' => '',
                'identity_type' => $hasIdentityTypeColumn ? '' : 'nip',
                'employee_number' => '',
                'subject' => '',
                'email' => '',
                'phone' => '',
                'username' => '',
            ];
            foreach ($columnMap as $index => $columnName) {
                $row[$columnName] = $values[$index] ?? '';
            }

            $rowErrors = [];
            foreach ($row as $value) {
                if (strpos($value, "\0") !== false || preg_match('//u', $value) !== 1) {
                    $rowErrors[] = 'Data mengandung karakter yang tidak didukung atau bukan UTF-8.';
                    break;
                }
            }
            if ($row['name'] === '' || app_teacher_csv_text_length($row['name']) > 150) {
                $rowErrors[] = 'Nama wajib diisi dan maksimal 150 karakter.';
            }
            $identityType = app_normalize_teacher_identity_type($row['identity_type']);
            if ($identityType === null) {
                $rowErrors[] = 'Jenis identitas harus NIP, NUPTK, atau lainnya.';
            } else {
                $row['identity_type'] = $identityType;
                $identityError = app_validate_teacher_identity($identityType, $row['employee_number']);
                if ($identityError !== null) {
                    $rowErrors[] = $identityError;
                }
            }
            if (app_teacher_csv_text_length($row['subject']) > 150) {
                $rowErrors[] = 'Mata pelajaran maksimal 150 karakter.';
            }
            if ($row['email'] !== ''
                && (app_teacher_csv_text_length($row['email']) > 254
                    || filter_var($row['email'], FILTER_VALIDATE_EMAIL) === false)
            ) {
                $rowErrors[] = 'Alamat email tidak valid atau terlalu panjang.';
            }
            if (app_teacher_csv_text_length($row['phone']) > 30) {
                $rowErrors[] = 'Nomor telepon maksimal 30 karakter.';
            }
            if (
                $row['username'] !== ''
                && !preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $row['username'])
            ) {
                $rowErrors[] = 'Username akun harus memiliki 3-80 karakter berupa huruf, angka, titik, garis bawah, atau tanda hubung.';
            }
            if ($row['username'] !== '') {
                $usernameKey = strtolower($row['username']);
                if (isset($seenUsernames[$usernameKey])) {
                    $rowErrors[] = 'Username akun berulang di dalam file.';
                } else {
                    $seenUsernames[$usernameKey] = true;
                }
            }

            if ($row['employee_number'] !== '' && $identityType !== null) {
                $identityKey = app_teacher_identity_key($row['employee_number']);
                if (isset($seenIdentityNumbers[$identityKey])) {
                    $rowErrors[] = 'Nomor identitas berulang di dalam file.';
                } else {
                    $seenIdentityNumbers[$identityKey] = true;
                    $duplicateStatement->execute([
                        'employee_number' => $row['employee_number'],
                    ]);
                    if ($duplicateStatement->fetchColumn() !== false) {
                        $rowErrors[] = 'Nomor identitas tersebut sudah terdaftar.';
                    }
                }
            }

            $account = null;
            if ($rowErrors === [] && $row['username'] !== '') {
                $accountStatement->execute(['username' => $row['username']]);
                $account = $accountStatement->fetch(PDO::FETCH_ASSOC);
                if ($account === false) {
                    $rowErrors[] = 'Username akun tidak ditemukan.';
                } elseif ($account['role'] !== 'teacher' || (int) $account['is_active'] !== 1) {
                    $rowErrors[] = 'Username harus merujuk ke akun Guru yang aktif.';
                } elseif (isset($seenAccountIds[(int) $account['id']])) {
                    $rowErrors[] = 'Akun Guru dipetakan lebih dari satu kali di dalam file.';
                } else {
                    $linkedAccountStatement->execute(['user_id' => $account['id']]);
                    if ($linkedAccountStatement->fetchColumn() !== false) {
                        $rowErrors[] = 'Akun Guru tersebut sudah ditautkan ke profil lain.';
                    } else {
                        $seenAccountIds[(int) $account['id']] = true;
                    }
                }
            }

            if ($rowErrors === []) {
                $row['csv_row'] = $csvRowNumber;
                $row['user_id'] = $account === null ? null : (int) $account['id'];
                $row['account_name'] = $account === null ? '' : (string) $account['name'];
                $row['username'] = $account === null ? '' : (string) $account['username'];
                $rows[] = $row;
            } else {
                foreach ($rowErrors as $rowError) {
                    $errors[] = ['row' => $csvRowNumber, 'message' => $rowError];
                }
            }
        }

        if ($dataRowCount === 0) {
            $errors[] = ['row' => 2, 'message' => 'CSV belum berisi data guru.'];
        }

        return ['rows' => $rows, 'errors' => $errors];
    } finally {
        fclose($stream);
    }
}

function app_commit_teacher_csv_import(PDO $pdo, array $rows, array $actor): array
{
    if ($rows === [] || count($rows) > 500) {
        throw new DomainException('Jumlah baris pratinjau tidak valid. Unggah kembali file CSV.');
    }

    $accountIds = [];
    $identityNumbers = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new DomainException('Pratinjau impor tidak valid. Unggah kembali file CSV.');
        }
        $identityType = app_normalize_teacher_identity_type((string) ($row['identity_type'] ?? ''));
        $employeeNumber = trim((string) ($row['employee_number'] ?? ''));
        if ($identityType === null || app_validate_teacher_identity($identityType, $employeeNumber) !== null) {
            throw new DomainException('Jenis atau nomor identitas pada pratinjau tidak valid. Unggah CSV kembali.');
        }
        $identityKey = app_teacher_identity_key($employeeNumber);
        if (isset($identityNumbers[$identityKey])) {
            throw new DomainException('Nomor identitas berulang di pratinjau. Unggah CSV kembali.');
        }
        $identityNumbers[$identityKey] = true;

        $username = trim((string) ($row['username'] ?? ''));
        $rawUserId = $row['user_id'] ?? null;
        if ($username === '' && ($rawUserId === null || $rawUserId === '')) {
            continue;
        }
        $userId = filter_var($rawUserId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (
            $username === ''
            || $userId === false
            || $userId === null
            || !preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $username)
            || isset($accountIds[(int) $userId])
        ) {
            throw new DomainException('Pemetaan akun pada pratinjau tidak valid atau berulang. Unggah CSV kembali.');
        }
        $accountIds[(int) $userId] = true;
    }

    $pdo->beginTransaction();
    try {
        $actorLock = $pdo->prepare(
            "SELECT id
             FROM users
             WHERE id = :id AND role = 'supervisor' AND is_active = 1
             FOR UPDATE"
        );
        $actorLock->execute(['id' => (int) ($actor['id'] ?? 0)]);
        if ($actorLock->fetchColumn() === false) {
            throw new DomainException('Akun Supervisor tidak aktif. Tidak ada profil yang diimpor.');
        }
        $duplicateStatement = $pdo->prepare(
            'SELECT id
             FROM teachers
             WHERE employee_number = :employee_number
             LIMIT 1 FOR UPDATE'
        );
        $accountLock = $pdo->prepare(
            "SELECT id, username, name, role, is_active
             FROM users
             WHERE id = :id
             LIMIT 1
             FOR UPDATE"
        );
        $linkedAccountStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
        );
        $insertStatement = $pdo->prepare(
            'INSERT INTO teachers (user_id, name, identity_type, employee_number, subject, email, phone)
             VALUES (:user_id, :name, :identity_type, :employee_number, :subject, :email, :phone)'
        );
        $renameAccount = $pdo->prepare(
            'UPDATE users
             SET name = :name
             WHERE id = :user_id AND role = \'teacher\''
        );
        $linkedCount = 0;
        foreach ($rows as $row) {
            $identityType = app_normalize_teacher_identity_type((string) $row['identity_type']);
            $employeeNumber = trim((string) ($row['employee_number'] ?? ''));
            $duplicateStatement->execute([
                'employee_number' => $employeeNumber,
            ]);
            if ($duplicateStatement->fetchColumn() !== false) {
                throw new DomainException(
                    'Data berubah setelah pratinjau: nomor identitas kini sudah terdaftar. Tidak ada profil yang diimpor; unggah CSV kembali.'
                );
            }

            $username = trim((string) ($row['username'] ?? ''));
            $rawUserId = $row['user_id'] ?? null;
            $userId = null;
            $account = null;
            if ($username !== '' || ($rawUserId !== null && $rawUserId !== '')) {
                $userId = filter_var($rawUserId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($userId === false || $userId === null || $username === '') {
                    throw new DomainException('Pemetaan akun berubah setelah pratinjau. Tidak ada profil yang diimpor; unggah CSV kembali.');
                }
                $accountLock->execute(['id' => $userId]);
                $account = $accountLock->fetch(PDO::FETCH_ASSOC);
                if (
                    $account === false
                    || $account['role'] !== 'teacher'
                    || (int) $account['is_active'] !== 1
                    || strcasecmp((string) $account['username'], $username) !== 0
                ) {
                    throw new DomainException('Akun tidak lagi aktif atau berubah setelah pratinjau. Tidak ada profil yang diimpor; unggah CSV kembali.');
                }
                $linkedAccountStatement->execute(['user_id' => $userId]);
                if ($linkedAccountStatement->fetchColumn() !== false) {
                    throw new DomainException('Akun sudah ditautkan setelah pratinjau. Tidak ada profil yang diimpor; unggah CSV kembali.');
                }
            }

            $insertStatement->execute([
                'user_id' => $userId,
                'name' => trim((string) $row['name']),
                'identity_type' => $identityType,
                'employee_number' => $employeeNumber,
                'subject' => trim((string) ($row['subject'] ?? '')) !== '' ? trim((string) $row['subject']) : null,
                'email' => trim((string) ($row['email'] ?? '')) !== '' ? trim((string) $row['email']) : null,
                'phone' => trim((string) ($row['phone'] ?? '')) !== '' ? trim((string) $row['phone']) : null,
            ]);
            if ($account !== null) {
                $renameAccount->execute([
                    'name' => trim((string) $row['name']),
                    'user_id' => $userId,
                ]);
                $linkedCount++;
            }
        }

        $summary = count($rows) . ' profil guru diimpor dari CSV.';
        if ($linkedCount > 0) {
            $summary .= ' ' . $linkedCount . ' akun Guru ditautkan.';
        }
        $summary .= ' Menunggu penetapan Supervisor oleh Kepala Sekolah.';
        app_write_audit_log(
            $pdo,
            $actor,
            'teacher.imported',
            'teacher_import',
            null,
            $summary
        );
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    return ['imported' => count($rows), 'linked' => $linkedCount];
}
