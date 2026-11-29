<?php

require_once __DIR__ . '/supervisor_assignments.php';

function app_find_schedule_conflict(
    PDO $pdo,
    int $teacherId,
    ?int $reviewerUserId,
    string $newStartAt,
    string $newEndAt,
    ?int $excludeScheduleId = null
): ?array {
    $excludeSql = $excludeScheduleId === null ? '' : ' AND s.id <> :exclude_schedule_id';
    $overlapSql = "
        AND s.scheduled_at < :new_end_at
        AND DATE_ADD(s.scheduled_at, INTERVAL s.duration_minutes MINUTE) > :new_start_at
        $excludeSql
        LIMIT 1";
    $parameters = [
        'new_end_at' => $newEndAt,
        'new_start_at' => $newStartAt,
    ];
    if ($excludeScheduleId !== null) {
        $parameters['exclude_schedule_id'] = $excludeScheduleId;
    }

    $teacherStatement = $pdo->prepare(
        "SELECT s.id
         FROM schedules s
         WHERE s.teacher_id = :teacher_id
           AND s.status IN ('pending', 'approved')
           $overlapSql"
    );
    $teacherStatement->execute($parameters + ['teacher_id' => $teacherId]);
    $teacherConflictId = $teacherStatement->fetchColumn();
    if ($teacherConflictId !== false) {
        return ['resource' => 'teacher', 'schedule_id' => (int) $teacherConflictId];
    }

    if ($reviewerUserId === null) {
        return null;
    }

    $reviewerStatement = $pdo->prepare(
        "SELECT s.id
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE " . app_supervisor_teacher_scope_sql('t', 'conflict_supervisor_id') . "
           AND s.status = 'approved'
           $overlapSql"
    );
    $reviewerStatement->execute($parameters + ['conflict_supervisor_id' => $reviewerUserId]);
    $reviewerConflictId = $reviewerStatement->fetchColumn();
    if ($reviewerConflictId !== false) {
        return ['resource' => 'supervisor', 'schedule_id' => (int) $reviewerConflictId];
    }

    return null;
}

function app_get_schedule_reminders(
    PDO $pdo,
    array $currentUser,
    DateTimeImmutable $now,
    int $leadHours = 24
): array {
    $windowEnd = $now->modify('+' . $leadHours . ' hours');
    $parameters = [
        'window_start' => $now->format('Y-m-d H:i:s'),
        'window_end' => $windowEnd->format('Y-m-d H:i:s'),
    ];

    if (app_user_is_supervisory_role($currentUser)) {
        $scopeSql = app_supervisor_teacher_scope_sql('t', 'reminder_supervisor_id');
        $parameters['reminder_supervisor_id'] = (int) $currentUser['id'];
    } elseif ($currentUser['role'] === 'teacher') {
        $scopeSql = 't.user_id = :user_id';
        $parameters['user_id'] = (int) $currentUser['id'];
    } else {
        return [];
    }

    $statement = $pdo->prepare(
        "SELECT s.id, s.scheduled_at, s.duration_minutes, s.class_name,
                t.name AS teacher_name
         FROM schedules s
         JOIN teachers t ON t.id = s.teacher_id
         WHERE $scopeSql
           AND s.status = 'approved'
           AND s.scheduled_at >= :window_start
           AND s.scheduled_at <= :window_end
         ORDER BY s.scheduled_at ASC, s.id ASC"
    );
    $statement->execute($parameters);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}
