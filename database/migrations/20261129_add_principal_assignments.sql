ALTER TABLE users
    MODIFY role ENUM('admin', 'principal', 'supervisor', 'teacher') NOT NULL;

CREATE TABLE IF NOT EXISTS supervisor_teacher_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supervisor_user_id BIGINT UNSIGNED NOT NULL,
    teacher_id BIGINT UNSIGNED NOT NULL,
    assigned_by_user_id BIGINT UNSIGNED NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignment_pair_dates
        (supervisor_user_id, teacher_id, starts_on, ends_on),
    KEY idx_assignment_supervisor_active_dates
        (supervisor_user_id, is_active, starts_on, ends_on),
    KEY idx_assignment_teacher_active_dates
        (teacher_id, is_active, starts_on, ends_on),
    CONSTRAINT fk_assignment_supervisor
        FOREIGN KEY (supervisor_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_teacher
        FOREIGN KEY (teacher_id) REFERENCES teachers (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_assignment_assigned_by
        FOREIGN KEY (assigned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
