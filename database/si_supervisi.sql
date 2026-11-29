CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'principal', 'supervisor', 'teacher') NOT NULL,
    email VARCHAR(254) NULL,
    phone VARCHAR(30) NULL,
    photo_path VARCHAR(255) NULL,
    signature_path VARCHAR(255) NULL,
    signature_consent_at DATETIME NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS school_settings (
    id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    school_name VARCHAR(150) NULL,
    principal_name VARCHAR(150) NULL,
    principal_signature_path VARCHAR(255) NULL,
    principal_signature_consent_at DATETIME NULL,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_school_settings_updated_by
        FOREIGN KEY (updated_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO school_settings (id)
VALUES (1);

CREATE TABLE IF NOT EXISTS teachers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NULL,
    name VARCHAR(150) NOT NULL,
    identity_type ENUM('nip', 'nuptk', 'other') NOT NULL DEFAULT 'other',
    employee_number VARCHAR(50) NULL,
    subject VARCHAR(150) NULL,
    email VARCHAR(254) NULL,
    phone VARCHAR(30) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_teachers_user_id (user_id),
    UNIQUE KEY uq_teachers_employee_number (employee_number),
    CONSTRAINT fk_teachers_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS schedules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    teacher_id BIGINT UNSIGNED NOT NULL,
    class_name VARCHAR(50) NULL,
    academic_year VARCHAR(9) NULL,
    semester ENUM('Ganjil', 'Genap') NULL,
    scheduled_at DATETIME NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    status ENUM('pending', 'approved', 'rejected', 'completed', 'cancelled')
        NOT NULL DEFAULT 'pending',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_schedules_teacher_id (teacher_id),
    KEY idx_schedules_status_scheduled_at (status, scheduled_at),
    KEY idx_schedules_reviewed_by_user_id (reviewed_by_user_id),
    CONSTRAINT fk_schedules_teacher
        FOREIGN KEY (teacher_id) REFERENCES teachers (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_schedules_reviewer
        FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS supervision_documents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schedule_id BIGINT UNSIGNED NOT NULL,
    category ENUM('lesson_plan', 'classroom_photo') NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_path VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL,
    review_status ENUM('pending', 'approved', 'revision_requested', 'not_required')
        NOT NULL DEFAULT 'not_required',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    review_notes TEXT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supervision_documents_stored_path (stored_path),
    KEY idx_supervision_documents_schedule_category (schedule_id, category),
    KEY idx_supervision_documents_uploaded_by (uploaded_by_user_id),
    KEY idx_supervision_documents_reviewer (reviewed_by_user_id),
    CONSTRAINT fk_supervision_documents_schedule
        FOREIGN KEY (schedule_id) REFERENCES schedules (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_supervision_documents_uploader
        FOREIGN KEY (uploaded_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT fk_supervision_documents_reviewer
        FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message VARCHAR(255) NOT NULL,
    target_path VARCHAR(255) NOT NULL,
    entity_type VARCHAR(32) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_user_created (user_id, created_at, id),
    KEY idx_notifications_user_read (user_id, read_at),
    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS observations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schedule_id BIGINT UNSIGNED NOT NULL,
    stage ENUM('pre_observation', 'class_observation', 'follow_up') NOT NULL,
    observed_at DATETIME NOT NULL,
    notes LONGTEXT NULL,
    recommendations LONGTEXT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_observations_schedule_stage (schedule_id, stage),
    KEY idx_observations_created_by_user_id (created_by_user_id),
    CONSTRAINT fk_observations_schedule
        FOREIGN KEY (schedule_id) REFERENCES schedules (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_observations_creator
        FOREIGN KEY (created_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS indicators (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(50) NOT NULL,
    name VARCHAR(200) NOT NULL,
    description TEXT NULL,
    max_score DECIMAL(6,2) UNSIGNED NOT NULL DEFAULT 100.00,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_indicators_code (code),
    KEY idx_indicators_active_sort (is_active, sort_order)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS observation_scores (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    observation_id BIGINT UNSIGNED NOT NULL,
    indicator_id BIGINT UNSIGNED NOT NULL,
    score DECIMAL(6,2) UNSIGNED NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_observation_scores_observation_indicator
        (observation_id, indicator_id),
    KEY idx_observation_scores_indicator_id (indicator_id),
    CONSTRAINT fk_observation_scores_observation
        FOREIGN KEY (observation_id) REFERENCES observations (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_observation_scores_indicator
        FOREIGN KEY (indicator_id) REFERENCES indicators (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

INSERT IGNORE INTO indicators
    (code, name, description, max_score, sort_order, is_active)
VALUES
    ('A-1a', 'RPP', NULL, 4.00, 1, 1),
    ('A-1b', 'Instrumen Penilaian / Evaluasi', NULL, 4.00, 2, 1),
    ('A-1c', 'Buku Penilaian', NULL, 4.00, 3, 1),
    ('A-1d', 'Jurnal Mengajar', NULL, 4.00, 4, 1),
    ('A-1e', 'Buku Paket', NULL, 4.00, 5, 1),
    ('A-2a', 'Mengucapkan Salam dan Menanyakan Kabar Siswa', NULL, 4.00, 6, 1),
    ('A-2b', 'Mengecek Kesiapan Siswa', NULL, 4.00, 7, 1),
    ('A-2c', 'Mencatat Kehadiran Siswa', NULL, 4.00, 8, 1),
    ('A-2d', 'Mengecek Kebersihan dan Kerapihan Kelas', NULL, 4.00, 9, 1),
    ('A-2e', 'Memberikan Apresiasi Karakter (Religius dan Sosial)', NULL, 4.00, 10, 1),
    ('A-3a', 'Memotivasi Siswa / Ice Breaking / Dinamika', NULL, 4.00, 11, 1),
    ('A-3b', 'Pretest Materi Sebelumnya', NULL, 4.00, 12, 1),
    ('A-3c', 'Mengaitkan Pelajaran Sebelumnya dengan yang Akan Dipelajari', NULL, 4.00, 13, 1),
    ('A-3d', 'Menyampaikan Tujuan Pembelajaran', NULL, 4.00, 14, 1),
    ('A-3e', 'Menjelaskan Prosedur Kegiatan Belajar yang Akan Dilakukan', NULL, 4.00, 15, 1),
    ('B-4a', 'Menunjukkan Penguasaan Materi', NULL, 4.00, 16, 1),
    ('B-4b', 'Mengaitkan Materi dengan Pengetahuan Lainnya', NULL, 4.00, 17, 1),
    ('B-4c', 'Menyampaikan Materi dengan Jelas', NULL, 4.00, 18, 1),
    ('B-4d', 'Menjelaskan secara Hirarki (Sesuai Langkah yang Direncanakan)', NULL, 4.00, 19, 1),
    ('B-4e', 'Mengaitkan Materi Pembelajaran dengan Duniawi dan Ukhrowi', NULL, 4.00, 20, 1),
    ('B-5a', 'Kesesuaian Model Pembelajaran (Project, Problem, Discovery, dan Lain-lain)', NULL, 4.00, 21, 1),
    ('B-5b', 'Pembelajaran Memungkinkan Tumbuhnya Kebiasaan Positif', NULL, 4.00, 22, 1),
    ('B-5c', 'Pembelajaran Menumbuhkan Keaktifan Siswa', NULL, 4.00, 23, 1),
    ('B-5d', 'Pembelajaran Kontekstual Terkait Fenomena atau Kenyataan Sehari-hari', NULL, 4.00, 24, 1),
    ('B-5e', 'Pembelajaran Berkesan, Menyenangkan, dan Menyentuh Hati', NULL, 4.00, 25, 1),
    ('B-6a', 'Membuka Pembelajaran', NULL, 4.00, 26, 1),
    ('B-6b', 'Melakukan Proses Eksplorasi', NULL, 4.00, 27, 1),
    ('B-6c', 'Melakukan Proses Elaborasi', NULL, 4.00, 28, 1),
    ('B-6d', 'Melakukan Proses Konfirmasi', NULL, 4.00, 29, 1),
    ('B-6e', 'Menutup Pembelajaran', NULL, 4.00, 30, 1),
    ('B-7a', 'Partisipasi Aktif Siswa secara Tertib', NULL, 4.00, 31, 1),
    ('B-7b', 'Sikap Terbuka terhadap Respons Siswa', NULL, 4.00, 32, 1),
    ('B-7c', 'Memberikan Reward', NULL, 4.00, 33, 1),
    ('B-7d', 'Melaksanakan Aturan Tata Tertib Kelas', NULL, 4.00, 34, 1),
    ('B-7e', 'Lebih dari 85% Siswa Antusias', NULL, 4.00, 35, 1);

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_name VARCHAR(150) NOT NULL,
    actor_username VARCHAR(80) NOT NULL,
    actor_role VARCHAR(30) NOT NULL,
    event_type VARCHAR(60) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    summary VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_logs_created_at (created_at),
    KEY idx_audit_logs_actor_created_at (actor_user_id, created_at),
    KEY idx_audit_logs_event_created_at (event_type, created_at),
    KEY idx_audit_logs_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_logs_actor
        FOREIGN KEY (actor_user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
