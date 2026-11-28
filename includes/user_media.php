<?php

function app_store_user_media_upload(array $file, int $userId, string $kind, int $maxBytes): string
{
    $allowedKinds = ['photo', 'signature'];
    if (!in_array($kind, $allowedKinds, true) || $userId < 1) {
        throw new RuntimeException('Jenis media pengguna tidak valid.');
    }

    if (!isset($file['error'], $file['tmp_name'], $file['size']) || !is_int($file['error'])) {
        throw new InvalidArgumentException('Data unggahan tidak valid.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Unggahan gambar gagal. Pilih ulang file dan coba lagi.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('File unggahan tidak dapat diverifikasi.');
    }
    if ((int) $file['size'] < 1 || (int) $file['size'] > $maxBytes) {
        throw new InvalidArgumentException('Ukuran gambar melebihi batas yang diizinkan.');
    }

    $imageInfo = getimagesize($file['tmp_name']);
    if ($imageInfo === false || $imageInfo[0] > 10000 || $imageInfo[1] > 10000) {
        throw new InvalidArgumentException('File harus berupa gambar yang valid dengan ukuran dimensi yang wajar.');
    }

    $extensionsByMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $mimeType = $imageInfo['mime'] ?? '';
    if (!isset($extensionsByMime[$mimeType])) {
        throw new InvalidArgumentException('Format gambar yang diizinkan adalah JPG, PNG, atau WebP.');
    }

    $userDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . 'storage' . DIRECTORY_SEPARATOR
        . 'user-media' . DIRECTORY_SEPARATOR . $userId;
    if (!is_dir($userDirectory) && !mkdir($userDirectory, 0750, true) && !is_dir($userDirectory)) {
        throw new RuntimeException('Folder penyimpanan media tidak dapat dibuat.');
    }

    $filename = $kind . '-' . bin2hex(random_bytes(16)) . '.' . $extensionsByMime[$mimeType];
    $absolutePath = $userDirectory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
        throw new RuntimeException('Gambar gagal disimpan ke penyimpanan server.');
    }

    return 'storage/user-media/' . $userId . '/' . $filename;
}

function app_delete_user_media(?string $relativePath): void
{
    if ($relativePath === null || $relativePath === '') {
        return;
    }

    $expectedPrefix = 'storage/user-media/';
    if (strpos($relativePath, $expectedPrefix) !== 0) {
        throw new RuntimeException('Jalur media lama tidak berada di penyimpanan yang diizinkan.');
    }

    $storageRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'user-media');
    $absolutePath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
    if ($storageRoot === false || $absolutePath === false) {
        return;
    }

    $rootPrefix = $storageRoot . DIRECTORY_SEPARATOR;
    if (strpos($absolutePath, $rootPrefix) !== 0) {
        throw new RuntimeException('Jalur media lama tidak aman.');
    }
    if (is_file($absolutePath) && !unlink($absolutePath)) {
        error_log('Unable to remove old user media file: ' . $absolutePath);
    }
}
