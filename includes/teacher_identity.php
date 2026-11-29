<?php

function app_teacher_identity_types(): array
{
    return [
        'nip' => 'NIP',
        'nuptk' => 'NUPTK',
        'other' => 'Identitas lain',
    ];
}

function app_normalize_teacher_identity_type(string $identityType): ?string
{
    $normalized = strtolower(trim($identityType));
    if ($normalized === 'lainnya' || $normalized === 'identitas_lain' || $normalized === 'identitas lain') {
        return 'other';
    }

    return isset(app_teacher_identity_types()[$normalized]) ? $normalized : null;
}

function app_validate_teacher_identity(string $identityType, string $value): ?string
{
    $normalizedType = app_normalize_teacher_identity_type($identityType);
    if ($normalizedType === null) {
        return 'Pilih jenis identitas Guru.';
    }
    if ($value === '') {
        return 'Nomor identitas wajib diisi.';
    }
    $valueLength = function_exists('mb_strlen') && preg_match('//u', $value) === 1
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
    if ($valueLength > 50 || strpos($value, "\0") !== false || preg_match('//u', $value) !== 1) {
        return 'Nomor identitas tidak valid atau melebihi 50 karakter.';
    }
    if ($normalizedType === 'nip' && preg_match('/\A[0-9]{18}\z/', $value) !== 1) {
        return 'NIP harus terdiri dari tepat 18 digit angka.';
    }
    if ($normalizedType === 'nuptk' && preg_match('/\A[0-9]{16}\z/', $value) !== 1) {
        return 'NUPTK harus terdiri dari tepat 16 digit angka.';
    }

    return null;
}

function app_teacher_identity_key(string $value): string
{
    $normalizedValue = function_exists('mb_strtolower') && preg_match('//u', $value) === 1
        ? mb_strtolower(trim($value), 'UTF-8')
        : strtolower(trim($value));

    return $normalizedValue;
}
