<?php

function app_supervisor_has_consented_signature(PDO $pdo, int $userId): bool
{
    $statement = $pdo->prepare(
        'SELECT signature_path, signature_consent_at
         FROM users
         WHERE id = :user_id AND role IN (\'supervisor\', \'principal\') AND is_active = 1
         LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $profile = $statement->fetch(PDO::FETCH_ASSOC);

    return $profile !== false
        && trim((string) ($profile['signature_path'] ?? '')) !== ''
        && trim((string) ($profile['signature_consent_at'] ?? '')) !== '';
}

function app_require_supervisor_signature(PDO $pdo, array $user): void
{
    if (app_supervisor_has_consented_signature($pdo, (int) $user['id'])) {
        return;
    }

    $_SESSION['supervisor_signature_gate_flash'] = [
        'type' => 'warning',
        'message' => 'Sebelum mencatat observasi, unggah tanda tangan dan setujui penggunaannya pada halaman Profil Saya.',
    ];
    header('Location: ' . app_public_path('profile.php?setup=signature'));
    exit;
}
