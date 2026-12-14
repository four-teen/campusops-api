CREATE TABLE IF NOT EXISTS tbl_campus (
    campus_id INT UNSIGNED PRIMARY KEY, campus_name VARCHAR(150) NOT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active'
);
CREATE TABLE IF NOT EXISTS tbl_college (
    college_id INT UNSIGNED PRIMARY KEY, campus_id INT UNSIGNED NOT NULL,
    college_code VARCHAR(50) NOT NULL, college_name VARCHAR(150) NOT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    FOREIGN KEY (campus_id) REFERENCES tbl_campus (campus_id)
);
CREATE TABLE IF NOT EXISTS tbl_academic_years (
    ay_id INT UNSIGNED PRIMARY KEY, ay VARCHAR(30) NOT NULL UNIQUE
);
CREATE TABLE IF NOT EXISTS tbl_academic_settings (
    setting_id INT UNSIGNED PRIMARY KEY CHECK (setting_id = 1),
    current_ay_id INT UNSIGNED NOT NULL, current_semester TINYINT UNSIGNED NOT NULL CHECK (current_semester BETWEEN 1 AND 3),
    FOREIGN KEY (current_ay_id) REFERENCES tbl_academic_years (ay_id)
);
CREATE TABLE IF NOT EXISTS tbl_program (
    program_id INT UNSIGNED PRIMARY KEY, college_id INT UNSIGNED NOT NULL,
    program_code VARCHAR(100) NOT NULL, program_name VARCHAR(255) NOT NULL, major VARCHAR(255),
    FOREIGN KEY (college_id) REFERENCES tbl_college (college_id)
);
CREATE TABLE IF NOT EXISTS tbl_sections (
    section_id INT UNSIGNED PRIMARY KEY, program_id INT UNSIGNED NOT NULL, ay_id INT UNSIGNED NOT NULL,
    semester TINYINT UNSIGNED NOT NULL, year_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
    section_name VARCHAR(150), full_section VARCHAR(150) NOT NULL
);
CREATE TABLE IF NOT EXISTS tbl_faculty (
    faculty_id INT UNSIGNED PRIMARY KEY, first_name VARCHAR(150), middle_name VARCHAR(150),
    last_name VARCHAR(150), ext_name VARCHAR(50), status VARCHAR(30) NOT NULL DEFAULT 'active'
);
CREATE TABLE IF NOT EXISTS tbl_student_management (
    student_id INT UNSIGNED PRIMARY KEY, student_number VARCHAR(64) NOT NULL, first_name VARCHAR(150) NOT NULL,
    middle_name VARCHAR(150), last_name VARCHAR(150) NOT NULL, suffix_name VARCHAR(50), email_address VARCHAR(254),
    program_id INT UNSIGNED NOT NULL DEFAULT 0, ay_id INT UNSIGNED NOT NULL DEFAULT 0,
    semester TINYINT UNSIGNED NOT NULL DEFAULT 0, year_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
    source_file_name VARCHAR(255) NOT NULL DEFAULT '', source_sheet_name VARCHAR(255) NOT NULL DEFAULT '',
    source_row_number INT UNSIGNED NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY (student_number), KEY (email_address)
);
CREATE TABLE IF NOT EXISTS tbl_student_management_enrolled_subjects (
    student_enrollment_id INT UNSIGNED PRIMARY KEY, student_id INT UNSIGNED NOT NULL,
    college_id INT UNSIGNED NOT NULL, campus_id INT UNSIGNED NOT NULL, program_id INT UNSIGNED NOT NULL,
    section_id INT UNSIGNED DEFAULT 0, faculty_id INT UNSIGNED DEFAULT 0, offering_id INT UNSIGNED DEFAULT 0,
    subject_id INT UNSIGNED DEFAULT 0, ay_id INT UNSIGNED NOT NULL, semester TINYINT UNSIGNED NOT NULL,
    year_level TINYINT UNSIGNED DEFAULT 0, subject_code VARCHAR(80), descriptive_title VARCHAR(255), section_text VARCHAR(150),
    source_file_name VARCHAR(255) NOT NULL DEFAULT '', source_row_number INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY (college_id,campus_id,ay_id,semester,is_active,student_id), KEY (student_id,ay_id,semester,is_active),
    FOREIGN KEY (student_id) REFERENCES tbl_student_management (student_id)
);
CREATE TABLE IF NOT EXISTS tbl_student_class_clear_history (
    student_id INT UNSIGNED NOT NULL, college_id INT UNSIGNED NOT NULL, campus_id INT UNSIGNED NOT NULL,
    program_id INT UNSIGNED NOT NULL, ay_id INT UNSIGNED NOT NULL, semester TINYINT UNSIGNED NOT NULL,
    directory_retained TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (college_id,campus_id,ay_id,semester,program_id,student_id)
);
CREATE TABLE IF NOT EXISTS tbl_enrollment_headers (
    enrollment_header_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED,
    student_number VARCHAR(64), college_id INT UNSIGNED NOT NULL, campus_id INT UNSIGNED NOT NULL,
    program_id INT UNSIGNED NOT NULL, section_id INT UNSIGNED NOT NULL, ay_id INT UNSIGNED NOT NULL,
    semester TINYINT UNSIGNED NOT NULL, workflow_status VARCHAR(30) NOT NULL, approved_by INT, approved_at DATETIME,
    KEY (college_id,campus_id,student_id,ay_id,semester)
);
CREATE TABLE IF NOT EXISTS tbl_student_faculty_evaluations (
    college_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, faculty_id INT UNSIGNED NOT NULL,
    ay_id INT UNSIGNED NOT NULL, semester TINYINT UNSIGNED NOT NULL, submission_status VARCHAR(30) NOT NULL,
    PRIMARY KEY (college_id,student_id,faculty_id,ay_id,semester)
);
CREATE TABLE IF NOT EXISTS tbl_useraccount (
    user_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(150) NOT NULL, email VARCHAR(254) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL DEFAULT '', role ENUM('management','archived') NOT NULL DEFAULT 'archived',
    status ENUM('active','inactive') NOT NULL DEFAULT 'inactive', can_administer TINYINT(1) NOT NULL DEFAULT 0, college_id INT UNSIGNED
);
CREATE TABLE IF NOT EXISTS tbl_useraccount_faculty_links (
    user_id INT NOT NULL PRIMARY KEY, faculty_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (user_id) REFERENCES tbl_useraccount (user_id), FOREIGN KEY (faculty_id) REFERENCES tbl_faculty (faculty_id)
);
CREATE TABLE IF NOT EXISTS student_google_identities (
    student_id INT UNSIGNED NOT NULL PRIMARY KEY, google_sub VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    FOREIGN KEY (student_id) REFERENCES tbl_student_management (student_id)
);
CREATE TABLE IF NOT EXISTS campusops_imports (
    import_name VARCHAR(60) NOT NULL PRIMARY KEY, imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
