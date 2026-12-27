<?php
require_once __DIR__ . '/account_access.php';
require_once __DIR__ . '/platform_scope.php';

function campusops_platform_id(array $input, string $key, string $message): int
{
    $value = $input[$key] ?? null;
    $id = is_string($value) || is_int($value)
        ? filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>4294967295]]) : false;
    if ($id === false) throw new DomainException($message);
    return $id;
}

function campusops_platform_text(array $input, string $key, int $limit, string $message): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value)) throw new DomainException($message);
    $value = trim($value);
    if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit || preg_match('/[[:cntrl:]]/u', $value)) {
        throw new DomainException($message);
    }
    return $value;
}

function campusops_platform_organization(mysqli $conn, int $orgId, bool $lock = false): array
{
    $row = synk_management_query($conn, "SELECT o.organization_id,o.organization_name,o.organization_code,o.status,
        c.college_id,c.college_name,c.status AS college_status,p.campus_id,p.campus_name,p.status AS campus_status
        FROM tbl_management_organizations o JOIN tbl_college c ON c.college_id=o.college_id
        JOIN tbl_campus p ON p.campus_id=c.campus_id WHERE o.organization_id=?" . ($lock ? ' FOR UPDATE' : ''),
        'i', [$orgId])[0] ?? null;
    if (!$row) throw new DomainException('Choose an existing organization.');
    foreach (['organization_id','college_id','campus_id'] as $key) $row[$key] = (int)$row[$key];
    return $row;
}

function campusops_platform_supervisors(mysqli $conn, array $scope): array
{
    $records = synk_management_query($conn, "SELECT u.user_id,u.username,u.email,u.role,u.status,f.faculty_id,
        CONCAT_WS(' ',f.first_name,f.last_name,f.ext_name) AS faculty_name, f.status AS faculty_status
        FROM tbl_useraccount u JOIN tbl_useraccount_faculty_links l ON l.user_id=u.user_id
        JOIN tbl_faculty f ON f.faculty_id=l.faculty_id
        WHERE u.role='management' AND u.management_organization_id=? AND u.management_college_id=?
        ORDER BY f.last_name,f.first_name,u.user_id", 'ii', [$scope['organization_id'],$scope['college_id']]);
    foreach ($records as &$record) {
        $record['eligible'] = $record['status'] === 'active' && $record['faculty_status'] === 'active'
            && synk_management_faculty_supervisor($conn, $record)
            && campusops_account_enabled($conn, $record['email'])
            && !synk_student_login_directory_for_officer($conn, $record['email']);
    }
    return $records;
}

function campusops_platform_data(mysqli $conn, array $admin): array
{
    $adminId = (int)$admin['platform_admin_id'];
    $canProvision = campusops_platform_can_provision($conn, $admin);
    $campuses = synk_management_query($conn, "SELECT campus_id,campus_name FROM tbl_campus
        WHERE status='active' ORDER BY campus_name");
    $colleges = synk_management_query($conn, "SELECT c.college_id,c.campus_id,c.college_code,c.college_name FROM tbl_college c
        JOIN tbl_campus p ON p.campus_id=c.campus_id WHERE c.status='active' AND p.status='active'
        ORDER BY c.college_name");
    $organizations = synk_management_query($conn, 'SELECT o.organization_id,o.organization_name,o.organization_code,o.status,
        c.college_id,c.college_name,p.campus_id,p.campus_name
        FROM campusops_platform_assignments a JOIN tbl_management_organizations o ON o.organization_id=a.organization_id
        JOIN tbl_college c ON c.college_id=o.college_id JOIN tbl_campus p ON p.campus_id=c.campus_id
        WHERE a.platform_admin_id=? ORDER BY p.campus_name,c.college_name,o.organization_name', 'i', [$adminId]);
    $unassigned = $canProvision ? synk_management_query($conn, 'SELECT o.organization_id,o.organization_name,o.organization_code,o.status,
        c.college_id,c.college_name,p.campus_id,p.campus_name
        FROM tbl_management_organizations o JOIN tbl_college c ON c.college_id=o.college_id
        JOIN tbl_campus p ON p.campus_id=c.campus_id
        WHERE NOT EXISTS (SELECT 1 FROM campusops_platform_assignments a WHERE a.organization_id=o.organization_id)
        ORDER BY p.campus_name,c.college_name,o.organization_name') : [];
    if (!$canProvision) {
        $campusIds = array_column($organizations, 'campus_id');
        $collegeIds = array_column($organizations, 'college_id');
        $campuses = array_values(array_filter($campuses, static fn(array $row): bool => in_array($row['campus_id'], $campusIds, true)));
        $colleges = array_values(array_filter($colleges, static fn(array $row): bool => in_array($row['college_id'], $collegeIds, true)));
    }
    $audit = synk_management_query($conn, 'SELECT a.action,a.detail,a.recorded_at,o.organization_name,p.email
        FROM campusops_platform_audit a JOIN campusops_platform_admins p ON p.platform_admin_id=a.platform_admin_id
        JOIN tbl_management_organizations o ON o.organization_id=a.organization_id
        JOIN campusops_platform_assignments scope ON scope.organization_id=o.organization_id
        WHERE scope.platform_admin_id=? ORDER BY a.audit_id DESC LIMIT 30', 'i', [$adminId]);
    return ['email'=>$admin['email'], 'campuses'=>$campuses, 'colleges'=>$colleges,
        'organizations'=>$organizations, 'unassigned_organizations'=>$unassigned, 'audit'=>$audit, 'school_domain'=>synk_auth_settings()['allowed_domain'],
        'can_provision'=>$canProvision];
}

function campusops_platform_detail(mysqli $conn, int $orgId): array
{
    $organization = campusops_platform_organization($conn, $orgId);
    $period = synk_management_fetch_current_period($conn, $organization);
    $source = synk_management_import_source($organization, $period);
    $counts = synk_management_query($conn, 'SELECT COUNT(DISTINCT s.student_id) AS students ' . $source['sql'],
        $source['types'], $source['values'])[0];
    return ['organization'=>$organization, 'supervisors'=>campusops_platform_supervisors($conn, $organization),
        'academic_period'=>$period['term_text'], 'exam_term'=>$period['exam_term'],
        'period_configured'=>$period['period_version'] !== '0', 'student_count'=>(int)$counts['students']];
}

function campusops_platform_find_faculty(mysqli $conn, array $admin, array $input): array
{
    campusops_platform_require_organization($conn, $admin,
        campusops_platform_id($input, 'organization_id', 'Choose an organization.'));
    $search = campusops_platform_text($input, 'search', 100, 'Enter a faculty name to search.');
    $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    return synk_management_query($conn, "SELECT faculty_id, CONCAT_WS(' ',first_name,middle_name,last_name,ext_name) AS faculty_name
        FROM tbl_faculty WHERE status='active' AND CONCAT_WS(' ',first_name,middle_name,last_name,ext_name) LIKE ? ESCAPE '!'
        ORDER BY last_name,first_name,faculty_id LIMIT 30", 's', [$pattern]);
}

function campusops_platform_audit(mysqli $conn, int $adminId, int $orgId, string $action, string $detail): void
{
    synk_management_execute($conn, 'INSERT INTO campusops_platform_audit (platform_admin_id,organization_id,action,detail)
        VALUES (?,?,?,?)', 'iiss', [$adminId,$orgId,$action,$detail]);
}

// These operations run in the same transaction as their audit entries.
function campusops_platform_create_organization(mysqli $conn, int $adminId, array $input): array
{
    $campus = campusops_platform_id($input, 'campus_id', 'Choose a campus.');
    $college = campusops_platform_id($input, 'college_id', 'Choose a college.');
    $name = campusops_platform_text($input, 'organization_name', 150, 'Enter an organization name up to 150 characters.');
    $code = strtoupper(campusops_platform_text($input, 'organization_code', 30, 'Enter an organization code up to 30 characters.'));
    if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,29}$/D', $code)) {
        throw new DomainException('Use letters, numbers, hyphens, or underscores for the code. Start with a letter or number.');
    }
    $scope = synk_management_query($conn, "SELECT c.college_id FROM tbl_college c JOIN tbl_campus p ON p.campus_id=c.campus_id
        WHERE p.campus_id=? AND c.college_id=? AND p.status='active' AND c.status='active' FOR UPDATE", 'ii', [$campus,$college]);
    if (!$scope) throw new DomainException('Choose an active college in the selected campus.');
    try {
        synk_management_execute($conn, "INSERT INTO tbl_management_organizations (college_id,organization_code,organization_name,status)
            VALUES (?,?,?,'INACTIVE')", 'iss', [$college,$code,$name]);
    } catch (mysqli_sql_exception $error) {
        if ($error->getCode() === 1062) throw new DomainException('That organization code already exists in this college.');
        throw $error;
    }
    $id = (int)$conn->insert_id;
    campusops_platform_audit($conn, $adminId, $id, 'CREATED', 'Created as inactive.');
    campusops_platform_assignment_change($conn, $adminId, $adminId, $id, true);
    return ['organization_id'=>$id, 'message'=>'Organization created. Assign a faculty supervisor to continue.'];
}

function campusops_platform_assign_supervisor(mysqli $conn, int $adminId, array $scope, array $input): array
{
    $facultyId = campusops_platform_id($input, 'faculty_id', 'Select a faculty member from the search results.');
    $email = synk_normalize_email(campusops_platform_text($input, 'email', 254, 'Enter the supervisor’s school Google email.'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)
        || !synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain'])) {
        throw new DomainException('Enter a valid school Google email for the supervisor.');
    }
    $faculty = synk_management_query($conn, "SELECT CONCAT_WS(' ',first_name,last_name,ext_name) AS name FROM tbl_faculty
        WHERE faculty_id=? AND status='active' FOR UPDATE", 'i', [$facultyId])[0] ?? null;
    if (!$faculty) throw new DomainException('Choose an active faculty member.');
    if (synk_student_login_directory_for_officer($conn, $email)) {
        throw new DomainException('That email is listed as a student account. Use the faculty member’s school email.');
    }
    $linked = synk_management_query($conn, 'SELECT u.email FROM tbl_useraccount_faculty_links l
        JOIN tbl_useraccount u ON u.user_id=l.user_id WHERE l.faculty_id=? FOR UPDATE', 'i', [$facultyId]);
    foreach ($linked as $link) {
        if (synk_normalize_email($link['email']) !== $email) {
            throw new DomainException('That faculty member already has a different account email in CampusOps.');
        }
    }

    $account = synk_management_query($conn, 'SELECT u.*,l.faculty_id FROM tbl_useraccount u
        LEFT JOIN tbl_useraccount_faculty_links l ON u.user_id=l.user_id WHERE u.email=? FOR UPDATE', 's', [$email])[0] ?? null;
    if ($account) {
        if ($account['role'] !== 'management' || $account['status'] !== 'active'
            || (int)$account['management_organization_id'] !== $scope['organization_id']
            || (int)$account['management_college_id'] !== $scope['college_id']
            || synk_management_officer_record($conn, (int)$account['user_id'])
            || ($account['faculty_id'] !== null && (int)$account['faculty_id'] !== $facultyId)) {
            throw new DomainException('That email is already in use with a different CampusOps assignment.');
        }
        if ((int)$account['faculty_id'] === $facultyId) {
            return ['organization_id'=>$scope['organization_id'], 'message'=>'This faculty supervisor is already assigned.'];
        }
        $userId = (int)$account['user_id'];
    } else {
        $name = mb_substr(trim($faculty['name']) ?: $email, 0, 150, 'UTF-8');
        synk_management_execute($conn, "INSERT INTO tbl_useraccount
            (username,email,password,role,status,auth_provider,management_college_id,management_organization_id)
            VALUES (?,?,'','management','active','google',?,?)", 'ssii',
            [$name,$email,$scope['college_id'],$scope['organization_id']]);
        $userId = (int)$conn->insert_id;
    }
    synk_management_execute($conn, 'INSERT INTO tbl_useraccount_faculty_links (user_id,faculty_id) VALUES (?,?)',
        'ii', [$userId,$facultyId]);
    campusops_platform_audit($conn, $adminId, $scope['organization_id'], 'SUPERVISOR_ASSIGNED', $email);
    campusops_log_account_access($conn, $adminId, $email, 'ORGANIZATION', true);
    return ['organization_id'=>$scope['organization_id'], 'message'=>'Faculty supervisor assigned.'];
}

function campusops_platform_set_status(mysqli $conn, int $adminId, array $scope, string $action, array $input): array
{
    $activating = $action === 'activate';
    $status = $activating ? 'ACTIVE' : 'INACTIVE';
    $id = $scope['organization_id'];
    if ($scope['status'] === $status) {
        return ['organization_id'=>$id, 'message'=>$activating ? 'Organization is already active.' : 'Organization is already inactive.'];
    }
    if ($activating) {
        if (!array_filter(campusops_platform_supervisors($conn, $scope), static fn(array $row): bool => $row['eligible'])) {
            throw new DomainException('Assign an active faculty supervisor before activating the organization.');
        }
        $period = synk_management_fetch_current_period($conn, $scope, true);
        if ($period['period_version'] === '0') {
            $term = synk_management_exam_term($input['exam_term'] ?? null);
            synk_management_execute($conn, 'INSERT INTO tbl_management_period_settings
                (organization_id,college_id,ay_id,semester,current_exam_term) VALUES (?,?,?,?,?)',
                'iiiis', [$id,$scope['college_id'],$period['ay_id'],$period['semester'],$term]);
            $period['period_text'] = $period['term_text'] . ' - ' . synk_management_exam_term_options()[$term];
        }
    }
    synk_management_execute($conn, 'UPDATE tbl_management_organizations SET status=? WHERE organization_id=?', 'si', [$status,$id]);
    campusops_platform_audit($conn, $adminId, $id, $activating ? 'ACTIVATED' : 'DEACTIVATED',
        $activating ? $period['period_text'] : 'Organization access disabled.');
    return ['organization_id'=>$id, 'message'=>$activating ? 'Organization activated.' : 'Organization deactivated.'];
}
