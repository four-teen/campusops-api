CREATE TABLE IF NOT EXISTS campusops_platform_admins (
    platform_admin_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL UNIQUE,
    google_sub VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_platform_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    platform_admin_id INT UNSIGNED NOT NULL,
    organization_id INT UNSIGNED NOT NULL,
    action ENUM('CREATED','SUPERVISOR_ASSIGNED','ACTIVATED','DEACTIVATED') NOT NULL,
    detail VARCHAR(500) NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id),
    FOREIGN KEY (organization_id) REFERENCES tbl_management_organizations (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_attendance_suspensions (
    student_id INT UNSIGNED NOT NULL PRIMARY KEY,
    FOREIGN KEY (student_id) REFERENCES tbl_student_management (student_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_account_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    platform_admin_id INT UNSIGNED NOT NULL,
    account_email VARCHAR(254) NOT NULL,
    account_role ENUM('PLATFORM','ORGANIZATION','ATTENDANCE') NOT NULL,
    access_enabled TINYINT(1) NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_account_audit_email (account_email, audit_id),
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_account_profiles (
    email VARCHAR(254) NOT NULL PRIMARY KEY,
    display_name VARCHAR(150) NULL,
    status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_account_profile_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    platform_admin_id INT UNSIGNED NOT NULL,
    account_email VARCHAR(254) NOT NULL,
    change_type ENUM('DETAILS','STATUS') NOT NULL,
    detail VARCHAR(150) NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_account_profile_audit_email (account_email, audit_id),
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_platform_provisioners (
    platform_admin_id INT UNSIGNED NOT NULL PRIMARY KEY,
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_platform_assignments (
    platform_admin_id INT UNSIGNED NOT NULL,
    organization_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (platform_admin_id, organization_id),
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id),
    FOREIGN KEY (organization_id) REFERENCES tbl_management_organizations (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campusops_platform_assignment_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id INT UNSIGNED NOT NULL,
    platform_admin_id INT UNSIGNED NOT NULL,
    organization_id INT UNSIGNED NOT NULL,
    assigned TINYINT(1) NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actor_id) REFERENCES campusops_platform_admins (platform_admin_id),
    FOREIGN KEY (platform_admin_id) REFERENCES campusops_platform_admins (platform_admin_id),
    FOREIGN KEY (organization_id) REFERENCES tbl_management_organizations (organization_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
