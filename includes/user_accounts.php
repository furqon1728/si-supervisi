<?php

function app_user_account_deletion_blockers(PDO $pdo, int $userId): array
{
    $statement = $pdo->prepare(
        'SELECT u.email, u.phone, u.photo_path, u.signature_path, u.signature_consent_at,
                (u.updated_at > u.created_at) AS account_updated_after_creation,
                EXISTS (SELECT 1 FROM teachers WHERE user_id = :teacher_user_id) AS has_teacher_profile,
                EXISTS (SELECT 1 FROM school_settings WHERE updated_by_user_id = :school_editor_id) AS updated_school_settings,
                EXISTS (SELECT 1 FROM schedules WHERE reviewed_by_user_id = :schedule_reviewer_id) AS reviewed_schedules,
                EXISTS (SELECT 1 FROM supervision_documents WHERE uploaded_by_user_id = :document_uploader_id) AS uploaded_documents,
                EXISTS (SELECT 1 FROM supervision_documents WHERE reviewed_by_user_id = :document_reviewer_id) AS reviewed_documents,
                EXISTS (SELECT 1 FROM observations WHERE created_by_user_id = :observation_creator_id) AS created_observations,
                EXISTS (SELECT 1 FROM supervisor_teacher_assignments WHERE supervisor_user_id = :assignment_supervisor_id) AS has_supervisor_assignments,
                EXISTS (SELECT 1 FROM audit_logs WHERE actor_user_id = :audit_actor_id) AS has_audit_activity
         FROM users u
         WHERE u.id = :user_id
         LIMIT 1'
    );
    $statement->execute([
        'teacher_user_id' => $userId,
        'school_editor_id' => $userId,
        'schedule_reviewer_id' => $userId,
        'document_uploader_id' => $userId,
        'document_reviewer_id' => $userId,
        'observation_creator_id' => $userId,
        'assignment_supervisor_id' => $userId,
        'audit_actor_id' => $userId,
        'user_id' => $userId,
    ]);
    $account = $statement->fetch(PDO::FETCH_ASSOC);
    if ($account === false) {
        return ['Akun tidak ditemukan.'];
    }

    $blockers = [];
    if ((int) $account['account_updated_after_creation'] > 0) {
        $blockers[] = 'akun sudah diubah setelah dibuat';
    }

    $activityChecks = [
        'has_teacher_profile' => 'akun tertaut ke data guru',
        'updated_school_settings' => 'akun pernah mengubah data sekolah',
        'reviewed_schedules' => 'akun pernah meninjau jadwal',
        'uploaded_documents' => 'akun pernah mengunggah dokumen supervisi',
        'reviewed_documents' => 'akun pernah meninjau dokumen supervisi',
        'created_observations' => 'akun pernah mencatat observasi',
        'has_supervisor_assignments' => 'akun memiliki riwayat penugasan Supervisor–Guru',
        'has_audit_activity' => 'akun memiliki riwayat aktivitas',
    ];
    foreach ($activityChecks as $column => $message) {
        if ((int) $account[$column] > 0) {
            $blockers[] = $message;
        }
    }

    if (
        trim((string) ($account['email'] ?? '')) !== ''
        || trim((string) ($account['phone'] ?? '')) !== ''
        || trim((string) ($account['photo_path'] ?? '')) !== ''
        || trim((string) ($account['signature_path'] ?? '')) !== ''
        || trim((string) ($account['signature_consent_at'] ?? '')) !== ''
    ) {
        $blockers[] = 'akun sudah memiliki data profil';
    }

    return $blockers;
}
