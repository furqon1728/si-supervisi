<?php

function app_supervision_document_policy(): array
{
    return [
        'lesson_plan' => [
            'label' => 'RPP / Modul Ajar',
            'max_bytes' => 10 * 1024 * 1024,
            'max_files' => 1,
        ],
        'classroom_photo' => [
            'label' => 'Foto pembelajaran',
            'max_bytes' => 5 * 1024 * 1024,
            'max_files' => 5,
        ],
    ];
}

function app_supervision_document_stage(string $category): string
{
    return $category === 'lesson_plan' ? 'pre_observation' : 'class_observation';
}

function app_normalize_supervision_uploads(array $files): array
{
    foreach (['name', 'tmp_name', 'error', 'size'] as $key) {
        if (!array_key_exists($key, $files)) {
            throw new InvalidArgumentException('Data file unggahan tidak lengkap.');
        }
    }

    $uploads = [];
    if (is_array($files['name'])) {
        foreach ($files['name'] as $index => $name) {
            $upload = [
                'name' => $name,
                'tmp_name' => $files['tmp_name'][$index] ?? null,
                'error' => $files['error'][$index] ?? null,
                'size' => $files['size'][$index] ?? null,
            ];
            if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (!is_string($upload['name']) || !is_string($upload['tmp_name']) || !is_int($upload['error']) || !is_numeric($upload['size'])) {
                throw new InvalidArgumentException('Data file unggahan tidak valid.');
            }
            $upload['size'] = (int) $upload['size'];
            $uploads[] = $upload;
        }
    } else {
        if ($files['error'] === UPLOAD_ERR_NO_FILE) {
            return [];
        }
        if (!is_string($files['name']) || !is_string($files['tmp_name']) || !is_int($files['error']) || !is_numeric($files['size'])) {
            throw new InvalidArgumentException('Data file unggahan tidak valid.');
        }
        $files['size'] = (int) $files['size'];
        $uploads[] = $files;
    }

    return $uploads;
}

function app_zip_contains_paths(string $path, array $requiredPaths): bool
{
    $fileSize = filesize($path);
    if ($fileSize === false || $fileSize < 22) {
        return false;
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }

    $tailLength = min($fileSize, 65557);
    if (fseek($handle, $fileSize - $tailLength) !== 0) {
        fclose($handle);
        return false;
    }
    $tail = fread($handle, $tailLength);
    $endRecordOffset = is_string($tail) ? strrpos($tail, "PK\x05\x06") : false;
    if ($endRecordOffset === false || strlen($tail) - $endRecordOffset < 22) {
        fclose($handle);
        return false;
    }

    $endRecord = unpack(
        'vdisk_number/vcentral_disk/ventries_on_disk/ventries_total/Vcentral_size/Vcentral_offset/vcomment_length',
        substr($tail, $endRecordOffset + 4, 18)
    );
    $absoluteEndRecordOffset = $fileSize - $tailLength + $endRecordOffset;
    if (
        $endRecord === false
        || $endRecord['disk_number'] !== 0
        || $endRecord['central_disk'] !== 0
        || $endRecord['entries_on_disk'] !== $endRecord['entries_total']
        || $endRecord['entries_total'] > 20000
        || $endRecord['central_offset'] + $endRecord['central_size'] > $absoluteEndRecordOffset
        || fseek($handle, $endRecord['central_offset']) !== 0
    ) {
        fclose($handle);
        return false;
    }

    $foundPaths = [];
    $bytesRead = 0;
    for ($entryNumber = 0; $entryNumber < $endRecord['entries_total']; $entryNumber++) {
        $header = fread($handle, 46);
        if (!is_string($header) || strlen($header) !== 46 || substr($header, 0, 4) !== "PK\x01\x02") {
            fclose($handle);
            return false;
        }
        $entryLengths = unpack('vname_length/vextra_length/vcomment_length', substr($header, 28, 6));
        $entryName = fread($handle, $entryLengths['name_length']);
        if (!is_string($entryName) || strlen($entryName) !== $entryLengths['name_length']) {
            fclose($handle);
            return false;
        }
        if (in_array($entryName, $requiredPaths, true)) {
            $foundPaths[$entryName] = true;
        }
        $skipLength = $entryLengths['extra_length'] + $entryLengths['comment_length'];
        if ($skipLength > 0 && fseek($handle, $skipLength, SEEK_CUR) !== 0) {
            fclose($handle);
            return false;
        }
        $bytesRead += 46 + $entryLengths['name_length'] + $skipLength;
    }

    fclose($handle);
    if ($bytesRead !== $endRecord['central_size']) {
        return false;
    }

    foreach ($requiredPaths as $requiredPath) {
        if (!isset($foundPaths[$requiredPath])) {
            return false;
        }
    }

    return true;
}

function app_store_supervision_document(array $file, int $scheduleId, string $category): array
{
    $policy = app_supervision_document_policy();
    if ($scheduleId < 1 || !isset($policy[$category])) {
        throw new RuntimeException('Jenis dokumen supervisi tidak valid.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'Ukuran file melampaui batas server.',
            UPLOAD_ERR_FORM_SIZE => 'Ukuran file melampaui batas formulir.',
            UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian. Coba unggah ulang.',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara untuk unggahan tidak tersedia.',
            UPLOAD_ERR_CANT_WRITE => 'Server gagal menulis file unggahan.',
            UPLOAD_ERR_EXTENSION => 'Unggahan dihentikan oleh konfigurasi server.',
        ];
        throw new InvalidArgumentException($messages[$file['error']] ?? 'Unggahan file gagal. Pilih ulang file dan coba lagi.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('File unggahan tidak dapat diverifikasi.');
    }
    if ($file['size'] < 1 || $file['size'] > $policy[$category]['max_bytes']) {
        $maxMegabytes = (int) ($policy[$category]['max_bytes'] / (1024 * 1024));
        throw new InvalidArgumentException('Ukuran ' . $policy[$category]['label'] . ' maksimal ' . $maxMegabytes . ' MB per file.');
    }

    $originalName = str_replace('\\', '/', $file['name']);
    $originalName = basename($originalName);
    $originalName = preg_replace('/[\x00-\x1F\x7F]/', '', $originalName);
    $originalName = trim((string) $originalName, " .\t\n\r\0\x0B");
    if ($originalName === '') {
        throw new InvalidArgumentException('Nama file tidak valid.');
    }
    $nameLength = function_exists('mb_strlen')
        ? mb_strlen($originalName, 'UTF-8')
        : strlen($originalName);
    if ($nameLength > 255) {
        throw new InvalidArgumentException('Nama file maksimal 255 karakter.');
    }
    $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
    if (!function_exists('finfo_open')) {
        throw new RuntimeException('Validasi tipe file tidak tersedia pada server.');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        throw new RuntimeException('Validasi tipe file gagal dimulai.');
    }
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!is_string($mimeType)) {
        throw new InvalidArgumentException('Tipe file tidak dapat diverifikasi.');
    }

    if ($category === 'lesson_plan') {
        if ($extension === 'pdf' && $mimeType === 'application/pdf') {
            $signature = file_get_contents($file['tmp_name'], false, null, 0, 5);
            if ($signature !== '%PDF-') {
                throw new InvalidArgumentException('File PDF tidak valid.');
            }
        } elseif ($extension === 'docx' && in_array($mimeType, [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip',
            'application/x-zip-compressed',
        ], true)) {
            if (!app_zip_contains_paths($file['tmp_name'], ['[Content_Types].xml', 'word/document.xml'])) {
                throw new InvalidArgumentException('File DOCX tidak valid.');
            }
            $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        } else {
            throw new InvalidArgumentException('Format RPP/Modul Ajar yang diizinkan adalah PDF atau DOCX.');
        }
    } else {
        $imageInfo = getimagesize($file['tmp_name']);
        $extensionsByMime = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (
            $imageInfo === false
            || $imageInfo[0] > 10000
            || $imageInfo[1] > 10000
            || !isset($extensionsByMime[$imageInfo['mime'] ?? ''])
            || !in_array($extension, [$extensionsByMime[$imageInfo['mime']], $imageInfo['mime'] === 'image/jpeg' ? 'jpeg' : ''], true)
            || $mimeType !== $imageInfo['mime']
        ) {
            throw new InvalidArgumentException('Foto harus berupa JPG, PNG, atau WebP yang valid.');
        }
        $mimeType = $imageInfo['mime'];
        $extension = $extensionsByMime[$mimeType];
    }

    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . 'storage' . DIRECTORY_SEPARATOR
        . 'supervision-documents' . DIRECTORY_SEPARATOR . $scheduleId;
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Folder penyimpanan dokumen supervisi tidak dapat dibuat.');
    }

    $filename = $category . '-' . bin2hex(random_bytes(16)) . '.' . $extension;
    $absolutePath = $directory . DIRECTORY_SEPARATOR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $absolutePath)) {
        throw new RuntimeException('File gagal disimpan ke penyimpanan server.');
    }

    return [
        'original_name' => $originalName,
        'stored_path' => 'storage/supervision-documents/' . $scheduleId . '/' . $filename,
        'mime_type' => $mimeType,
        'file_size' => $file['size'],
    ];
}

function app_resolve_supervision_document_path(string $relativePath)
{
    $expectedPrefix = 'storage/supervision-documents/';
    if (strpos($relativePath, $expectedPrefix) !== 0) {
        return false;
    }

    $storageRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'supervision-documents');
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

function app_delete_supervision_document_file(string $relativePath): void
{
    $absolutePath = app_resolve_supervision_document_path($relativePath);
    if ($absolutePath !== false && !unlink($absolutePath)) {
        error_log('Unable to remove supervision document: ' . $absolutePath);
    }
}
