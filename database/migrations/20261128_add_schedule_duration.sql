ALTER TABLE schedules
    ADD COLUMN duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60
    AFTER scheduled_at;
