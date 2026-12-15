CREATE DATABASE IF NOT EXISTS hanna_srs
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE hanna_srs;

CREATE TABLE IF NOT EXISTS staff_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(40) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    role ENUM('director', 'manager', 'registrar', 'teacher', 'school_supervisor', 'education_office_chief') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_staff_username (username)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admission_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference CHAR(12) NOT NULL,
    first_name VARCHAR(80) NOT NULL,
    father_name VARCHAR(80) NOT NULL,
    grandfather_name VARCHAR(80) NOT NULL,
    sex ENUM('M', 'F') NOT NULL,
    birth_date_ec VARCHAR(40) NOT NULL,
    region VARCHAR(80) NOT NULL,
    zone VARCHAR(80) NOT NULL,
    woreda VARCHAR(100) NOT NULL DEFAULT '',
    grade TINYINT UNSIGNED NOT NULL,
    stream ENUM('', 'N', 'S') NOT NULL DEFAULT '',
    previous_school VARCHAR(160) NOT NULL DEFAULT '',
    guardian_name VARCHAR(160) NOT NULL,
    guardian_phone VARCHAR(40) NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_application_reference (reference),
    KEY idx_application_status_created (status, created_at)
) ENGINE=InnoDB;

ALTER TABLE staff_users
    MODIFY role ENUM('director', 'manager', 'registrar', 'teacher', 'school_supervisor', 'education_office_chief') NOT NULL;

CREATE TABLE IF NOT EXISTS student_accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    application_id BIGINT UNSIGNED NOT NULL,
    student_id VARCHAR(24) NOT NULL,
    full_name VARCHAR(240) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    status ENUM('active', 'disabled') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_student_application (application_id),
    UNIQUE KEY uq_student_id (student_id),
    CONSTRAINT fk_student_application FOREIGN KEY (application_id)
        REFERENCES admission_applications(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_course_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    teacher_id BIGINT UNSIGNED NOT NULL,
    grade TINYINT UNSIGNED NOT NULL,
    stream ENUM('', 'N', 'S') NOT NULL DEFAULT '',
    course_name VARCHAR(120) NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_teacher_course_assignment (teacher_id, grade, stream, course_name),
    KEY idx_course_assignment_class (grade, stream, course_name),
    CONSTRAINT fk_course_assignment_teacher FOREIGN KEY (teacher_id)
        REFERENCES staff_users(id) ON DELETE CASCADE,
    CONSTRAINT fk_course_assignment_creator FOREIGN KEY (assigned_by)
        REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS student_results (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_account_id BIGINT UNSIGNED NOT NULL,
    academic_year VARCHAR(20) NOT NULL,
    semester TINYINT UNSIGNED NOT NULL,
    course_name VARCHAR(120) NOT NULL,
    test_score DECIMAL(5,2) NOT NULL,
    assignment_score DECIMAL(5,2) NOT NULL,
    mid_exam_score DECIMAL(5,2) NOT NULL,
    final_exam_score DECIMAL(5,2) NOT NULL,
    status ENUM('draft', 'submitted', 'revision_requested', 'published') NOT NULL DEFAULT 'draft',
    updated_by BIGINT UNSIGNED NULL,
    published_by BIGINT UNSIGNED NULL,
    published_at TIMESTAMP NULL DEFAULT NULL,
    submitted_by BIGINT UNSIGNED NULL,
    submitted_at TIMESTAMP NULL DEFAULT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    review_note VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_student_result_course (student_account_id, academic_year, semester, course_name),
    KEY idx_student_result_visibility (student_account_id, status, academic_year, semester),
    CONSTRAINT fk_student_result_account FOREIGN KEY (student_account_id)
        REFERENCES student_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_student_result_editor FOREIGN KEY (updated_by)
        REFERENCES staff_users(id) ON DELETE SET NULL,
    CONSTRAINT fk_student_result_publisher FOREIGN KEY (published_by)
        REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE student_results
    MODIFY status ENUM('draft', 'submitted', 'revision_requested', 'published') NOT NULL DEFAULT 'draft',
    ADD COLUMN IF NOT EXISTS submitted_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS submitted_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS reviewed_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMP NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS review_note VARCHAR(500) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS student_attendance (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_account_id BIGINT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    status ENUM('present', 'absent', 'late', 'excused') NOT NULL,
    note VARCHAR(250) NOT NULL DEFAULT '',
    marked_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_student_attendance_day (student_account_id, attendance_date),
    KEY idx_attendance_date_status (attendance_date, status),
    CONSTRAINT fk_attendance_student FOREIGN KEY (student_account_id)
        REFERENCES student_accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_marker FOREIGN KEY (marked_by)
        REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS class_timetable (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    grade TINYINT UNSIGNED NOT NULL,
    stream ENUM('', 'N', 'S') NOT NULL DEFAULT '',
    weekday TINYINT UNSIGNED NOT NULL,
    period TINYINT UNSIGNED NOT NULL,
    starts_at TIME NOT NULL,
    ends_at TIME NOT NULL,
    course_name VARCHAR(120) NOT NULL,
    room VARCHAR(80) NOT NULL DEFAULT '',
    teacher_id BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_timetable_class_period (grade, stream, weekday, period),
    KEY idx_timetable_teacher_day (teacher_id, weekday, starts_at),
    CONSTRAINT fk_timetable_teacher FOREIGN KEY (teacher_id)
        REFERENCES staff_users(id) ON DELETE SET NULL,
    CONSTRAINT fk_timetable_editor FOREIGN KEY (updated_by)
        REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS homework_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    teacher_id BIGINT UNSIGNED NOT NULL,
    grade TINYINT UNSIGNED NOT NULL,
    stream ENUM('', 'N', 'S') NOT NULL DEFAULT '',
    course_name VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    instructions TEXT NOT NULL,
    due_date DATE NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_homework_class_due (grade, stream, due_date),
    CONSTRAINT fk_homework_teacher FOREIGN KEY (teacher_id)
        REFERENCES staff_users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS homework_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    homework_id BIGINT UNSIGNED NOT NULL,
    student_account_id BIGINT UNSIGNED NOT NULL,
    response_text TEXT NOT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_homework_student (homework_id, student_account_id),
    KEY idx_homework_submission_student (student_account_id, submitted_at),
    CONSTRAINT fk_homework_submission_assignment FOREIGN KEY (homework_id)
        REFERENCES homework_assignments(id) ON DELETE CASCADE,
    CONSTRAINT fk_homework_submission_student FOREIGN KEY (student_account_id)
        REFERENCES student_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS contact_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    phone VARCHAR(40) NOT NULL DEFAULT '',
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_message_unread_created (is_read, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS site_content (
    id TINYINT UNSIGNED NOT NULL,
    content_json LONGTEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_site_content_editor FOREIGN KEY (updated_by) REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS site_media (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slot ENUM('logo', 'hero', 'gallery') NOT NULL,
    filename VARCHAR(80) NOT NULL,
    title VARCHAR(120) NOT NULL,
    alt_text VARCHAR(180) NOT NULL DEFAULT '',
    mime_type ENUM('image/jpeg', 'image/png', 'image/webp') NOT NULL,
    size_bytes INT UNSIGNED NOT NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_site_media_filename (filename),
    KEY idx_site_media_slot_created (slot, created_at),
    CONSTRAINT fk_site_media_uploader FOREIGN KEY (uploaded_by) REFERENCES staff_users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE site_media
    MODIFY slot ENUM('logo', 'hero', 'hero_1', 'hero_2', 'hero_3', 'hero_4', 'hero_5', 'hero_6', 'hero_7', 'hero_8', 'gallery') NOT NULL;
