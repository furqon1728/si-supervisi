<?php

function app_notification_target_path_is_valid(string $targetPath): bool
{
    return preg_match(
        '/\A(?:schedules\.php#schedule-\d+|teacher\/supervision-documents\.php\?schedule_id=\d+|observation\.php\?schedule_id=\d+&stage=pre_observation)\z/',
        $targetPath
    ) === 1;
}

function app_create_notification(
    PDO $pdo,
    int $userId,
    string $eventType,
    string $title,
    string $message,
    string $targetPath,
    string $entityType,
    int $entityId
): void {
    $allowedEventTypes = [
        'schedule.requested',
        'schedule.created',
        'schedule.approved',
        'schedule.rejected',
        'document.uploaded',
        'document.approved',
        'document.revision_requested',
    ];
    if (
        $userId < 1
        || !in_array($eventType, $allowedEventTypes, true)
        || !app_notification_target_path_is_valid($targetPath)
        || $entityId < 1
        || !in_array($entityType, ['schedule', 'document'], true)
    ) {
        throw new InvalidArgumentException('Data notifikasi tidak valid.');
    }

    $titleLength = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
    $messageLength = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
    if ($titleLength > 150 || $messageLength > 255) {
        throw new InvalidArgumentException('Judul atau pesan notifikasi melebihi batas.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO notifications
            (user_id, event_type, title, message, target_path, entity_type, entity_id)
         VALUES
            (:user_id, :event_type, :title, :message, :target_path, :entity_type, :entity_id)'
    );
    $statement->execute([
        'user_id' => $userId,
        'event_type' => $eventType,
        'title' => $title,
        'message' => $message,
        'target_path' => $targetPath,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
    ]);
}

function app_notify_assigned_supervisors(
    PDO $pdo,
    int $teacherId,
    string $eventType,
    string $title,
    string $message,
    string $targetPath,
    string $entityType,
    int $entityId
): void {
    require_once __DIR__ . '/supervisor_assignments.php';
    $supervisors = app_get_active_teacher_supervisor_ids($pdo, $teacherId);

    foreach ($supervisors as $supervisorId) {
        app_create_notification(
            $pdo,
            (int) $supervisorId,
            $eventType,
            $title,
            $message,
            $targetPath,
            $entityType,
            $entityId
        );
    }
}

function app_get_unread_notification_count(PDO $pdo, int $userId): int
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM notifications
         WHERE user_id = :user_id AND read_at IS NULL'
    );
    $statement->execute(['user_id' => $userId]);

    return (int) $statement->fetchColumn();
}

function app_notification_navigation_item(PDO $pdo, array $currentUser): string
{
    if (!app_user_is_supervisory_role($currentUser) && ($currentUser['role'] ?? '') !== 'teacher') {
        return '';
    }

    $unreadCount = app_get_unread_notification_count($pdo, (int) $currentUser['id']);
    $badge = $unreadCount > 0
        ? '<span class="badge rounded-pill bg-warning text-dark ms-auto" aria-label="' . $unreadCount . ' belum dibaca">'
            . ($unreadCount > 99 ? '99+' : $unreadCount)
            . '</span>'
        : '';
    $href = htmlspecialchars(app_public_path('notifications.php'), ENT_QUOTES, 'UTF-8');
    $active = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'notifications.php'
        ? ' class="active"'
        : '';

    return '<li' . $active . '><a href="' . $href . '"><i class="fas fa-bell" aria-hidden="true"></i>'
        . '<span>Notifikasi</span>' . $badge . '</a></li>';
}
