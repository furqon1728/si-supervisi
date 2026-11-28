<?php

function app_store_school_signature_upload(array $file): string
{
    if (!isset($file['error'], $file['tmp_name'], $file['size']) || !is_int($file['error'])) {
        throw new InvalidArgumentException('Data unggahan tanda tangan tidak valid.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Ukuran file melampaui batas server.',
            UPLOAD_ERR_FORM_SIZE => 'Ukuran file melampaui batas formulir.',
            UPLOAD_ERR_PARTIAL => 'File tanda tangan hanya terunggah sebagian. Coba lagi.',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara untuk unggahan tidak tersedia.',
            UPLOAD_ERR_CANT_WRITE => 'Server gagal menulis file unggahan.',
            UPLOAD_ERR_EXTENSION => 'Unggahan dihentikan oleh konfigurasi server.',
        ];
        throw new InvalidArgumentException($messages[$file['error']] ?? 'Unggahan tanda tangan gagal. Pilih ulang file.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('File tanda tangan tidak dapat diverifikasi.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Ukuran tanda tangan kepala sekolah maksimal 2 MB.');
    }

    $imageInfo = getimagesize($file['tmp_name']);
    $extensionsByMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (
        $imageInfo === false
        || $imageInfo[0] > 10000
        || $imageInfo[1] > 10000
        || !isset($extensionsByMime[$imageInfo['mime'] ?? ''])
    ) {
        throw new InvalidArgumentException('Tanda tangan harus berupa gambar JPG atau PNG yang valid.');
    }

    if (!function_exists('finfo_open')) {
        throw new RuntimeException('Validasi tipe file tidak tersedia pada server.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        throw new RuntimeException('Validasi tipe file gagal dimulai.');
    }
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!is_string($mimeType) || $mimeType !== $imageInfo['mime']) {
        throw new InvalidArgumentException('Tipe file tanda tangan tidak dapat diverifikasi.');
    }

    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . 'storage' . DIRECTORY_SEPARATOR . 'school-media';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Folder tanda tangan sekolah tidak dapat dibuat.');
    }

    $filename = 'principal-signature-' . bin2hex(random_bytes(16)) . '.' . $extensionsByMime[$mimeType];
    $absolutePath = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
        throw new RuntimeException('Tanda tangan gagal disimpan ke penyimpanan server.');
    }

    return 'storage/school-media/' . $filename;
}

function app_resolve_school_media_path(string $relativePath)
{
    $expectedPrefix = 'storage/school-media/';
    if (strpos($relativePath, $expectedPrefix) !== 0) {
        return false;
    }

    $storageRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'school-media');
    $absolutePath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if (
        $storageRoot === false
        || $absolutePath === false
        || strpos($absolutePath, $storageRoot . DIRECTORY_SEPARATOR) !== 0
        || !is_file($absolutePath)
    ) {
        return false;
    }

    return $absolutePath;
}

function app_delete_school_media_file(?string $relativePath): void
{
    if ($relativePath === null || $relativePath === '') {
        return;
    }
    $absolutePath = app_resolve_school_media_path($relativePath);
    if ($absolutePath !== false && !unlink($absolutePath)) {
        error_log('Unable to remove school media file: ' . $absolutePath);
    }
}
