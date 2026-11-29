<?php

function app_backup_write_stream($stream, string $content): void
{
    $length = strlen($content);
    $offset = 0;
    while ($offset < $length) {
        $written = fwrite($stream, substr($content, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Gagal menulis file SQL backup.');
        }
        $offset += $written;
    }
}

function app_backup_quote_identifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function app_backup_remove_temp_file(string $path): bool
{
    if (!is_file($path)) {
        return true;
    }
    if (!@unlink($path)) {
        error_log('Unable to remove temporary backup file: ' . $path);
        return false;
    }
    return true;
}

function app_create_backup_archive(PDO $pdo, string $storagePath): string
{
    if (!class_exists(PharData::class) || !extension_loaded('zlib')) {
        throw new RuntimeException('Ekstensi Phar dan zlib diperlukan untuk membuat file backup .tar.gz.');
    }

    $storageRoot = realpath($storagePath);
    if ($storageRoot === false || !is_dir($storageRoot)) {
        throw new RuntimeException('Direktori storage tidak ditemukan.');
    }

    $sqlPath = tempnam(sys_get_temp_dir(), 'si-supervisi-sql-');
    if ($sqlPath === false) {
        throw new RuntimeException('Tidak dapat menyiapkan file SQL sementara.');
    }
    $tarPath = $sqlPath . '.tar';
    $archivePath = $tarPath . '.gz';
    $stream = null;
    $archive = null;
    register_shutdown_function(static function () use ($sqlPath, $tarPath, $archivePath, &$stream): void {
        if (is_resource($stream)) {
            @fclose($stream);
        }
        app_backup_remove_temp_file($sqlPath);
        app_backup_remove_temp_file($tarPath);
        app_backup_remove_temp_file($archivePath);
    });

    try {
        $stream = fopen($sqlPath, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Tidak dapat membuka file SQL sementara.');
        }

        $sqlMode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        if (!is_string($sqlMode)) {
            throw new RuntimeException('Mode SQL database gagal dibaca untuk backup.');
        }
        $quotedSqlMode = $pdo->quote($sqlMode);
        if ($quotedSqlMode === false) {
            throw new RuntimeException('Mode SQL database gagal dikodekan untuk backup.');
        }
        app_backup_write_stream(
            $stream,
            "-- SI-SUPERVISI database backup\n"
                . '-- Generated at ' . gmdate('Y-m-d\TH:i:s\Z') . "\n"
                . "SET NAMES utf8mb4;\n"
                . 'SET SQL_MODE = ' . $quotedSqlMode . ";\n"
                . "SET FOREIGN_KEY_CHECKS = 0;\n\n"
        );

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Tidak dapat memulai snapshot database untuk backup.');
        }

        $tables = $pdo->query(
            "SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME"
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($tables === []) {
            throw new RuntimeException('Database tidak memiliki tabel untuk dicadangkan.');
        }

        $columnsStatement = $pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
             ORDER BY ORDINAL_POSITION'
        );
        $binaryTypes = [
            'binary',
            'varbinary',
            'tinyblob',
            'blob',
            'mediumblob',
            'longblob',
        ];

        foreach ($tables as $tableName) {
            $quotedTable = app_backup_quote_identifier((string) $tableName);
            $createStatement = $pdo->query('SHOW CREATE TABLE ' . $quotedTable);
            $createRow = $createStatement->fetch(PDO::FETCH_ASSOC);
            $createSql = is_array($createRow) ? ($createRow['Create Table'] ?? null) : null;
            if (!is_string($createSql)) {
                throw new RuntimeException('Struktur tabel gagal dibaca untuk backup.');
            }

            app_backup_write_stream(
                $stream,
                "\n-- Table " . str_replace(["\r", "\n"], '', (string) $tableName) . "\n"
                    . $createSql . ";\n"
            );
        }

        app_backup_write_stream($stream, "\nSTART TRANSACTION;\n");
        foreach ($tables as $tableName) {
            $quotedTable = app_backup_quote_identifier((string) $tableName);
            $columnsStatement->execute(['table_name' => $tableName]);
            $columnRows = $columnsStatement->fetchAll(PDO::FETCH_ASSOC);
            $columns = [];
            $columnTypes = [];
            foreach ($columnRows as $columnRow) {
                if (preg_match('/\b(?:VIRTUAL|STORED) GENERATED\b/i', (string) $columnRow['EXTRA']) === 1) {
                    continue;
                }
                $columnName = (string) $columnRow['COLUMN_NAME'];
                $columns[] = $columnName;
                $columnTypes[$columnName] = (string) $columnRow['DATA_TYPE'];
            }

            if ($columns === []) {
                continue;
            }

            $quotedColumns = implode(', ', array_map('app_backup_quote_identifier', $columns));
            $dataStatement = $pdo->query(
                'SELECT ' . $quotedColumns . ' FROM ' . $quotedTable
            );
            while (($row = $dataStatement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $values = [];
                foreach ($columns as $columnName) {
                    $value = $row[$columnName];
                    if ($value === null) {
                        $values[] = 'NULL';
                    } elseif (in_array($columnTypes[$columnName], $binaryTypes, true)) {
                        $values[] = "X'" . bin2hex((string) $value) . "'";
                    } else {
                        $quotedValue = $pdo->quote((string) $value);
                        if ($quotedValue === false) {
                            throw new RuntimeException('Nilai database gagal dikodekan untuk backup.');
                        }
                        $values[] = $quotedValue;
                    }
                }
                app_backup_write_stream(
                    $stream,
                    'INSERT INTO ' . $quotedTable . ' (' . $quotedColumns . ') VALUES ('
                        . implode(', ', $values) . ");\n"
                );
            }
        }

        app_backup_write_stream(
            $stream,
            "\nCOMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n"
        );
        if (!@fclose($stream)) {
            $stream = null;
            throw new RuntimeException('File SQL backup gagal ditutup dengan benar.');
        }
        $stream = null;
        $pdo->rollBack();

        $manifest = json_encode(
            [
                'format_version' => 1,
                'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'contents' => ['database.sql', 'storage/'],
                'restore_target' => 'Database kosong dengan konfigurasi MySQL/MariaDB yang sesuai.',
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
        if (!is_string($manifest)) {
            throw new RuntimeException('Manifest backup gagal dibuat.');
        }

        $archive = new PharData($tarPath);
        $archive->addFile($sqlPath, 'database.sql');
        $archive->addFromString('manifest.json', $manifest . "\n");

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($storageRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $storagePrefix = rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                throw new RuntimeException('Direktori storage berisi tautan simbolis yang tidak dapat dicadangkan dengan aman.');
            }
            if (!$item->isFile()) {
                continue;
            }
            $filePath = $item->getRealPath();
            if ($filePath === false || strpos($filePath, $storagePrefix) !== 0) {
                throw new RuntimeException('Berkas storage berada di luar direktori backup yang diizinkan.');
            }
            $relativePath = str_replace('\\', '/', substr($filePath, strlen($storagePrefix)));
            foreach (explode('/', $relativePath) as $pathSegment) {
                if ($pathSegment === '' || $pathSegment === '.' || $pathSegment === '..') {
                    throw new RuntimeException('Nama berkas storage tidak aman untuk arsip backup.');
                }
            }
            $archive->addFile($filePath, 'storage/' . $relativePath);
        }

        $compressedArchive = $archive->compress(Phar::GZ);
        if ($compressedArchive === false) {
            throw new RuntimeException('Arsip backup gagal dikompresi.');
        }
        unset($compressedArchive);
        unset($archive);

        clearstatcache(true, $archivePath);
        if (!is_file($archivePath) || filesize($archivePath) === 0) {
            throw new RuntimeException('File arsip backup gagal dibuat.');
        }

        $sqlRemoved = app_backup_remove_temp_file($sqlPath);
        $tarRemoved = app_backup_remove_temp_file($tarPath);
        if (!$sqlRemoved || !$tarRemoved) {
            throw new RuntimeException('File sementara database tidak dapat dibersihkan dengan aman.');
        }
        return $archivePath;
    } catch (Throwable $exception) {
        if (is_resource($stream)) {
            @fclose($stream);
        }
        unset($archive);
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_backup_remove_temp_file($sqlPath);
        app_backup_remove_temp_file($tarPath);
        app_backup_remove_temp_file($archivePath);
        throw $exception;
    }
}
