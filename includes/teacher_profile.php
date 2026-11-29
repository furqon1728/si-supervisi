<?php

require_once __DIR__ . '/teacher_identity.php';

function app_get_teacher_profile_status(PDO $pdo, int $userId): array
{
    $statement = $pdo->prepare(
        'SELECT u.name,
                COALESCE(NULLIF(TRIM(u.email), \'\'), NULLIF(TRIM(t.email), \'\')) AS email,
                COALESCE(NULLIF(TRIM(u.phone), \'\'), NULLIF(TRIM(t.phone), \'\')) AS phone,
                t.identity_type, t.employee_number, t.subject,
                u.signature_path, u.signature_consent_at
         FROM users u
         LEFT JOIN teachers t ON t.user_id = u.id
         WHERE u.id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $profile = $statement->fetch(PDO::FETCH_ASSOC);

    $requiredFields = [
        'name' => 'Nama lengkap',
        'email' => 'Email',
        'phone' => 'Nomor telepon',
        'identity_type' => 'Jenis identitas',
        'employee_number' => 'Nomor identitas',
        'subject' => 'Mata pelajaran',
    ];
    $missingFields = [];
    foreach ($requiredFields as $field => $label) {
        if ($profile === false || trim((string) ($profile[$field] ?? '')) === '') {
            $missingFields[$field] = $label;
        }
    }

    return [
        'complete' => $missingFields === [],
        'missing_fields' => $missingFields,
        'required_fields' => $requiredFields,
        'signature_complete' => $profile !== false
            && trim((string) ($profile['signature_path'] ?? '')) !== ''
            && trim((string) ($profile['signature_consent_at'] ?? '')) !== '',
    ];
}

function app_require_teacher_profile(
    PDO $pdo,
    array $currentUser,
    bool $requireSignature = false
): array {
    $status = app_get_teacher_profile_status($pdo, (int) $currentUser['id']);
    if (!$status['complete']) {
        $_SESSION['teacher_profile_gate_flash'] = [
            'type' => 'warning',
            'message' => 'Lengkapi profil guru sebelum mengakses fitur lain. Data wajib yang belum diisi: '
                . implode(', ', array_values($status['missing_fields'])) . '.',
        ];
        header('Location: ' . app_public_path('profile.php?setup=1'));
        exit;
    }

    if ($requireSignature && !$status['signature_complete']) {
        $_SESSION['teacher_profile_gate_flash'] = [
            'type' => 'warning',
            'message' => 'Untuk mengajukan jadwal supervisi, unggah tanda tangan dan centang persetujuan penggunaan pada halaman profil.',
        ];
        header('Location: ' . app_public_path('profile.php?setup=signature'));
        exit;
    }

    return $status;
}
