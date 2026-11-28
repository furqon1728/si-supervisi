<?php
$appLocalConfig = [];
$localConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'local_config.php';
if (is_file($localConfigPath)) {
    $loadedLocalConfig = require $localConfigPath;
    if (!is_array($loadedLocalConfig)) {
        http_response_code(500);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "Konfigurasi lokal tidak valid.\n");
            exit(1);
        }
        exit('Konfigurasi lokal tidak valid.');
    }
    $appLocalConfig = $loadedLocalConfig;
}

$databaseConfig = $appLocalConfig['database'] ?? [];
if (!is_array($databaseConfig)) {
    http_response_code(500);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Konfigurasi database lokal tidak valid.\n");
        exit(1);
    }
    exit('Konfigurasi database lokal tidak valid.');
}

$host = $databaseConfig['host'] ?? 'localhost';
$dbname = $databaseConfig['name'] ?? 'si_supervisi';
$username = $databaseConfig['username'] ?? 'root';
$password = $databaseConfig['password'] ?? '';
if (!is_string($host) || trim($host) === '' || !is_string($dbname) || trim($dbname) === ''
    || !is_string($username) || trim($username) === '' || !is_string($password)
) {
    http_response_code(500);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Konfigurasi koneksi database tidak valid.\n");
        exit(1);
    }
    exit('Konfigurasi koneksi database tidak valid.');
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    if (PHP_SAPI === "cli") {
        fwrite(STDERR, "Koneksi database gagal.\n");
        exit(1);
    }
    exit("Koneksi database gagal.");
}