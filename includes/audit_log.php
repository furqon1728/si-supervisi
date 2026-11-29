<?php

function app_write_audit_log(
    PDO $pdo,
    array $actor,
    string $eventType,
    string $entityType,
    ?int $entityId,
    string $summary
): void {
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs
            (actor_user_id, actor_name, actor_username, actor_role, event_type, entity_type, entity_id, summary)
         VALUES
            (:actor_user_id, :actor_name, :actor_username, :actor_role, :event_type, :entity_type, :entity_id, :summary)'
    );
    $statement->execute([
        'actor_user_id' => isset($actor['id']) ? (int) $actor['id'] : null,
        'actor_name' => (string) ($actor['name'] ?? 'Pengguna'),
        'actor_username' => (string) ($actor['username'] ?? ''),
        'actor_role' => (string) ($actor['role'] ?? ''),
        'event_type' => $eventType,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'summary' => $summary,
    ]);
}
