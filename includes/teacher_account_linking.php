<?php

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/supervisor_assignments.php';
require_once __DIR__ . '/teacher_identity.php';

function app_parse_teacher_account_link_csv(PDO $pdo, string $filePath, int $supervisorUserId): array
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
        throw new RuntimeException('File CSV penautan akun tidak dapat dibaca.');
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

        $columnMap = [];
        $headerErrors = [];
        $legacyNipHeader = false;
        foreach ($header as $index => $headerValue) {
            if (!is_string($headerValue) || preg_match('//u', $headerValue) !== 1) {
                $headerErrors[] = ['row' => 1, 'message' => 'Header harus menggunakan teks UTF-8 yang valid.'];
                break;
            }
            $normalizedHeader = strtolower(trim($headerValue));
            if ($normalizedHeader === 'nip') {
                $legacyNipHeader = true;
            }
            $headerAliases = [
                'jenis_identitas' => 'identity_type',
                'identity_type' => 'identity_type',
                'nip' => 'employee_number',
                'nomor_identitas' => 'employee_number',
                'employee_number' => 'employee_number',
                'username' => 'username',
            ];
            if (!isset($headerAliases[$normalizedHeader])) {
                $headerErrors[] = ['row' => 1, 'message' => 'Kolom tidak dikenal. Gunakan jenis_identitas, nomor_identitas, dan username.'];
                continue;
            }
            $columnName = $headerAliases[$normalizedHeader];
            if (in_array($columnName, $columnMap, true)) {
                $headerErrors[] = ['row' => 1, 'message' => 'Header CSV memiliki kolom yang berulang.'];
                continue;
            }
            $columnMap[$index] = $columnName;
        }
        $hasIdentityTypeColumn = in_array('identity_type', $columnMap, true);
        $requiredHeaders = ['employee_number', 'username'];
        $requiredHeaderCount = count($requiredHeaders) + ($hasIdentityTypeColumn ? 1 : 0);
        if (count($header) < $requiredHeaderCount
            || count($header) > $requiredHeaderCount
            || (!$hasIdentityTypeColumn && !$legacyNipHeader)
            || !in_array('employee_number', $columnMap, true)
            || !in_array('username', $columnMap, true)
        ) {
            $headerErrors[] = ['row' => 1, 'message' => 'CSV harus memiliki jenis_identitas, nomor_identitas, dan username. Template lama dengan kolom nip tetap diterima sebagai NIP.'];
        }
        if ($headerErrors !== []) {
            return ['rows' => [], 'errors' => $headerErrors];
        }

        $teacherStatement = $pdo->prepare(
            'SELECT id, name, identity_type, employee_number, user_id
             FROM teachers
             WHERE identity_type = :identity_type
               AND employee_number = :employee_number
               AND ' . app_supervisor_teacher_scope_sql('teachers', 'assignment_supervisor_id') . '
             LIMIT 1'
        );
        $accountStatement = $pdo->prepare(
            'SELECT id, name, username, role, is_active
             FROM users
             WHERE username = :username
             LIMIT 1'
        );
        $linkedStatement = $pdo->prepare(
            'SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1'
        );
        $rows = [];
        $errors = [];
        $seenIdentityNumbers = [];
        $seenUsernames = [];
        $seenTeacherIds = [];
        $seenAccountIds = [];
        $csvRowNumber = 1;
        $dataRowCount = 0;
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $csvRowNumber++;
            $values = array_map(
                static function ($value): string {
                    return is_string($value) ? trim($value) : '';
                },
                $record
            );
            if (count(array_filter($values, static function (string $value): bool {
                return $value !== '';
            })) === 0) {
                continue;
            }

            $dataRowCount++;
            if ($dataRowCount > 500) {
                $errors[] = ['row' => $csvRowNumber, 'message' => 'Penautan dibatasi maksimal 500 baris data.'];
                break;
            }
            if (count($record) !== count($columnMap)) {
                $errors[] = ['row' => $csvRowNumber, 'message' => 'Jumlah kolom tidak sesuai dengan header CSV.'];
                continue;
            }

            $row = [
                'identity_type' => $hasIdentityTypeColumn ? '' : 'nip',
                'employee_number' => '',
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
            if (!preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $row['username'])) {
                $rowErrors[] = 'Username wajib diisi dengan 3-80 karakter berupa huruf, angka, titik, garis bawah, atau tanda hubung.';
            }

            $identityNumberKey = $identityType === null
                ? ''
                : app_teacher_identity_key($row['employee_number']);
            $usernameKey = strtolower($row['username']);
            if ($row['employee_number'] !== '' && $identityType !== null) {
                if (isset($seenIdentityNumbers[$identityNumberKey])) {
                    $rowErrors[] = 'Nomor identitas berulang di dalam file.';
                } else {
                    $seenIdentityNumbers[$identityNumberKey] = true;
                }
            }
            if ($row['username'] !== '') {
                if (isset($seenUsernames[$usernameKey])) {
                    $rowErrors[] = 'Username berulang di dalam file.';
                } else {
                    $seenUsernames[$usernameKey] = true;
                }
            }

            if ($rowErrors === []) {
                $teacherStatement->execute([
                    'identity_type' => $identityType,
                    'employee_number' => $row['employee_number'],
                    'assignment_supervisor_id' => $supervisorUserId,
                ]);
                $teacher = $teacherStatement->fetch(PDO::FETCH_ASSOC);
                if ($teacher === false) {
                    $rowErrors[] = 'Jenis dan nomor identitas tidak cocok dengan profil Guru yang terdaftar.';
                } elseif ($teacher['user_id'] !== null) {
                    $rowErrors[] = 'Profil guru ini sudah memiliki akun portal.';
                }

                $accountStatement->execute(['username' => $row['username']]);
                $account = $accountStatement->fetch(PDO::FETCH_ASSOC);
                if ($account === false) {
                    $rowErrors[] = 'Username tidak ditemukan.';
                } elseif ($account['role'] !== 'teacher' || (int) $account['is_active'] !== 1) {
                    $rowErrors[] = 'Akun harus merupakan akun Guru yang aktif.';
                } else {
                    $linkedStatement->execute(['user_id' => $account['id']]);
                    if ($linkedStatement->fetchColumn() !== false) {
                        $rowErrors[] = 'Akun tersebut sudah ditautkan ke profil guru lain.';
                    }
                }
            }

            if ($rowErrors === []) {
                $teacherId = (int) $teacher['id'];
                $accountId = (int) $account['id'];
                if (isset($seenTeacherIds[$teacherId])) {
                    $rowErrors[] = 'Profil guru dipetakan lebih dari satu kali di dalam file.';
                }
                if (isset($seenAccountIds[$accountId])) {
                    $rowErrors[] = 'Akun portal dipetakan lebih dari satu kali di dalam file.';
                }
                if ($rowErrors === []) {
                    $seenTeacherIds[$teacherId] = true;
                    $seenAccountIds[$accountId] = true;
                }
            }

            if ($rowErrors === []) {
                $rows[] = [
                    'csv_row' => $csvRowNumber,
                    'teacher_id' => (int) $teacher['id'],
                    'teacher_name' => (string) $teacher['name'],
                    'identity_type' => (string) $teacher['identity_type'],
                    'employee_number' => (string) $teacher['employee_number'],
                    'user_id' => (int) $account['id'],
                    'account_name' => (string) $account['name'],
                    'username' => (string) $account['username'],
                ];
            } else {
                foreach ($rowErrors as $rowError) {
                    $errors[] = ['row' => $csvRowNumber, 'message' => $rowError];
                }
            }
        }

        if ($dataRowCount === 0) {
            $errors[] = ['row' => 2, 'message' => 'CSV belum berisi pemetaan akun.'];
        }

        return ['rows' => $rows, 'errors' => $errors];
    } finally {
        fclose($stream);
    }
}

function app_commit_teacher_account_links(PDO $pdo, array $rows, array $actor): int
{
    if ($rows === []) {
        throw new DomainException('Tidak ada pemetaan akun untuk diproses.');
    }

    $teacherIds = [];
    $userIds = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new DomainException('Data pratinjau penautan tidak valid. Buat pratinjau baru.');
        }
        $teacherId = filter_var($row['teacher_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($row['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $identityType = app_normalize_teacher_identity_type((string) ($row['identity_type'] ?? ''));
        $employeeNumber = $row['employee_number'] ?? null;
        $username = $row['username'] ?? null;
        if (
            $teacherId === false
            || $teacherId === null
            || $userId === false
            || $userId === null
            || $identityType === null
            || !is_string($employeeNumber)
            || app_validate_teacher_identity($identityType, (string) $employeeNumber) !== null
            || !is_string($username)
            || !preg_match('/\A[a-zA-Z0-9._-]{3,80}\z/', $username)
        ) {
            throw new DomainException('Data pratinjau penautan tidak valid. Buat pratinjau baru.');
        }
        if (isset($teacherIds[$teacherId]) || isset($userIds[$userId])) {
            throw new DomainException('Satu profil atau akun muncul lebih dari sekali. Buat pratinjau baru.');
        }
        $teacherIds[$teacherId] = true;
        $userIds[$userId] = true;
    }

    usort($rows, static function (array $first, array $second): int {
        return (int) $first['teacher_id'] <=> (int) $second['teacher_id'];
    });

    $pdo->beginTransaction();
    try {
        $teacherLock = $pdo->prepare(
            'SELECT id, name, identity_type, employee_number, user_id
             FROM teachers
             WHERE id = :id
             LIMIT 1
             FOR UPDATE'
        );
        $accountLock = $pdo->prepare(
            'SELECT id, username, role, is_active
             FROM users
             WHERE id = :id
             LIMIT 1
             FOR UPDATE'
        );
        $linkedAccount = $pdo->prepare(
            'SELECT id
             FROM teachers
             WHERE user_id = :user_id AND id <> :teacher_id
             LIMIT 1'
        );
        $linkStatement = $pdo->prepare(
            'UPDATE teachers
             SET user_id = :user_id
             WHERE id = :teacher_id AND user_id IS NULL'
        );
        $renameAccount = $pdo->prepare(
            'UPDATE users
             SET name = :name
             WHERE id = :user_id AND role = \'teacher\''
        );

        foreach ($rows as $row) {
            $teacherId = (int) $row['teacher_id'];
            $userId = (int) $row['user_id'];
            $teacherLock->execute(['id' => $teacherId]);
            $teacher = $teacherLock->fetch(PDO::FETCH_ASSOC);
            $accountLock->execute(['id' => $userId]);
            $account = $accountLock->fetch(PDO::FETCH_ASSOC);
            if (
                $teacher === false
                || !app_supervisor_has_active_teacher_assignment(
                    $pdo,
                    (int) $actor['id'],
                    $teacherId
                )
                || $teacher['user_id'] !== null
                || (string) $teacher['identity_type'] !== (string) ($row['identity_type'] ?? '')
                || (string) $teacher['employee_number'] !== (string) ($row['employee_number'] ?? '')
                || $account === false
                || $account['role'] !== 'teacher'
                || (int) $account['is_active'] !== 1
                || strcasecmp((string) $account['username'], (string) ($row['username'] ?? '')) !== 0
            ) {
                throw new DomainException('Data profil atau akun berubah setelah pratinjau. Tidak ada akun yang ditautkan; buat pratinjau baru.');
            }

            $linkedAccount->execute([
                'user_id' => $userId,
                'teacher_id' => $teacherId,
            ]);
            if ($linkedAccount->fetchColumn() !== false) {
                throw new DomainException('Akun sudah ditautkan ke profil lain. Tidak ada akun yang ditautkan; buat pratinjau baru.');
            }

            $linkStatement->execute([
                'user_id' => $userId,
                'teacher_id' => $teacherId,
            ]);
            if ($linkStatement->rowCount() !== 1) {
                throw new DomainException('Penautan berubah saat diproses. Tidak ada akun yang ditautkan; buat pratinjau baru.');
            }
            $renameAccount->execute([
                'name' => $teacher['name'],
                'user_id' => $userId,
            ]);
        }

        app_write_audit_log(
            $pdo,
            $actor,
            'teacher.accounts_linked',
            'teacher_account_linking',
            null,
            count($rows) . ' akun Guru ditautkan ke profil guru dari CSV.'
        );
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    return count($rows);
}
