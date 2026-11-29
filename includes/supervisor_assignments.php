<?php

function app_supervisor_teacher_scope_sql(
    string $teacherAlias = 't',
    string $supervisorParameter = 'assignment_supervisor_id'
): string {
    if (
        preg_match('/\A[a-z][a-z0-9_]*\z/', $teacherAlias) !== 1
        || preg_match('/\A[a-z][a-z0-9_]*\z/', $supervisorParameter) !== 1
    ) {
        throw new InvalidArgumentException('Alias atau parameter cakupan penugasan tidak valid.');
    }

    return "EXISTS (
        SELECT 1
        FROM supervisor_teacher_assignments sta
        JOIN users su ON su.id = sta.supervisor_user_id
        WHERE sta.teacher_id = {$teacherAlias}.id
          AND sta.supervisor_user_id = :{$supervisorParameter}
          AND sta.is_active = 1
          AND sta.starts_on <= CURRENT_DATE()
          AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
          AND su.role IN ('supervisor', 'principal')
          AND su.is_active = 1
    )";
}

function app_supervisor_has_active_teacher_assignment(
    PDO $pdo,
    int $supervisorUserId,
    int $teacherId
): bool {
    $statement = $pdo->prepare(
        "SELECT 1
         FROM supervisor_teacher_assignments sta
         JOIN users su ON su.id = sta.supervisor_user_id
         WHERE sta.supervisor_user_id = :supervisor_user_id
           AND sta.teacher_id = :teacher_id
           AND sta.is_active = 1
           AND sta.starts_on <= CURRENT_DATE()
           AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
           AND su.role IN ('supervisor', 'principal')
           AND su.is_active = 1
         LIMIT 1"
    );
    $statement->execute([
        'supervisor_user_id' => $supervisorUserId,
        'teacher_id' => $teacherId,
    ]);

    return $statement->fetchColumn() !== false;
}

function app_get_active_teacher_supervisor_ids(PDO $pdo, int $teacherId): array
{
    $statement = $pdo->prepare(
        "SELECT DISTINCT sta.supervisor_user_id
         FROM supervisor_teacher_assignments sta
         JOIN users su ON su.id = sta.supervisor_user_id
         WHERE sta.teacher_id = :teacher_id
           AND sta.is_active = 1
           AND sta.starts_on <= CURRENT_DATE()
           AND (sta.ends_on IS NULL OR sta.ends_on >= CURRENT_DATE())
           AND su.role IN ('supervisor', 'principal')
           AND su.is_active = 1
         ORDER BY sta.supervisor_user_id"
    );
    $statement->execute(['teacher_id' => $teacherId]);

    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}
