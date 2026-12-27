<?php
require_once __DIR__ . '/platform_auth.php';

function campusops_platform_can_provision(mysqli $conn, array $admin): bool
{
    return (bool)synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_provisioners WHERE platform_admin_id=?',
        'i', [(int)$admin['platform_admin_id']]);
}

function campusops_platform_require_organization(mysqli $conn, array $admin, int $organizationId, bool $lock = false): int
{
    if (!synk_management_query($conn, 'SELECT organization_id FROM campusops_platform_assignments
        WHERE platform_admin_id=? AND organization_id=?' . ($lock ? ' FOR UPDATE' : ''), 'ii',
        [(int)$admin['platform_admin_id'],$organizationId])) {
        throw new SynkManagementPermissionDenied('This organization is outside your platform assignment.');
    }
    return $organizationId;
}

function campusops_platform_assignment_change(mysqli $conn, int $actorId, int $targetId, int $orgId, bool $assigned): void
{
    $sql = $assigned ? 'INSERT INTO campusops_platform_assignments (platform_admin_id,organization_id) VALUES (?,?)'
        : 'DELETE FROM campusops_platform_assignments WHERE platform_admin_id=? AND organization_id=?';
    synk_management_execute($conn, $sql, 'ii', [$targetId,$orgId]);
    synk_management_execute($conn, 'INSERT INTO campusops_platform_assignment_audit
        (actor_id,platform_admin_id,organization_id,assigned) VALUES (?,?,?,?)', 'iiii', [$actorId,$targetId,$orgId,(int)$assigned]);
}

// Accounts follow their staff, officer, platform, or current campus and college roster assignment.
function campusops_platform_account_scope_sql(): string
{
    return "SELECT LOWER(TRIM(u.email)) AS email,u.management_organization_id AS organization_id,0 AS roster
        FROM tbl_useraccount u WHERE u.role='management' AND u.management_organization_id IS NOT NULL
        UNION
        SELECT p.email,a.organization_id,0 FROM campusops_platform_assignments a
        JOIN campusops_platform_admins p ON p.platform_admin_id=a.platform_admin_id
        UNION
        SELECT LOWER(TRIM(s.email_address)),o.organization_id,1
        FROM (
            SELECT e.student_id,e.college_id,e.campus_id,e.ay_id,e.semester
            FROM tbl_student_management_enrolled_subjects e WHERE e.is_active=1
            UNION
            SELECT h.student_id,h.college_id,h.campus_id,h.ay_id,h.semester
            FROM tbl_student_class_clear_history h WHERE h.directory_retained=1
            UNION
            SELECT manual.student_id,p.college_id,c.campus_id,manual.ay_id,manual.semester
            FROM tbl_student_management manual JOIN tbl_program p ON p.program_id=manual.program_id
            JOIN tbl_college c ON c.college_id=p.college_id WHERE manual.source_sheet_name='DEAN MANUAL'
        ) roster JOIN tbl_academic_settings term ON term.setting_id=1 AND term.current_ay_id=roster.ay_id
            AND term.current_semester=roster.semester
        JOIN tbl_student_management s ON s.student_id=roster.student_id
        JOIN tbl_college c ON c.college_id=roster.college_id AND c.campus_id=roster.campus_id
        JOIN tbl_management_organizations o ON o.college_id=c.college_id WHERE s.email_address<>''";
}

function campusops_platform_account_context(mysqli $conn, array $admin, string $email): array
{
    $adminId = (int)$admin['platform_admin_id'];
    $linked = synk_management_query($conn, 'SELECT links.organization_id,MAX(links.roster) AS roster,
        MAX(own.platform_admin_id IS NOT NULL) AS allowed FROM ('
        . campusops_platform_account_scope_sql() . ') links LEFT JOIN campusops_platform_assignments own
        ON own.organization_id=links.organization_id AND own.platform_admin_id=? WHERE links.email=?
        GROUP BY links.organization_id', 'is', [$adminId,$email]);
    $allowed = array_filter($linked, static fn(array $row): bool => (bool)$row['allowed']);
    $self = synk_normalize_email($admin['email']) === $email;
    $canProvision = campusops_platform_can_provision($conn, $admin);
    $availableUnassigned = false;
    if (!$linked && $canProvision) {
        $grant = synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_admins WHERE email=?', 's', [$email]);
        $availableUnassigned = $grant
            ? (bool)synk_management_query($conn, "SELECT audit_id FROM campusops_account_audit
                WHERE platform_admin_id=? AND account_email=? AND account_role='PLATFORM' AND access_enabled=1 LIMIT 1",
                'is', [$adminId,$email])
            : !synk_find_useraccount_by_email($conn, $email) && !campusops_student_account($conn, $email);
    }
    if (!$self && !$allowed && !$availableUnassigned) {
        throw new SynkManagementPermissionDenied('This account is outside your assigned organizations.');
    }
    return ['organizations'=>array_map('intval', array_column($allowed, 'organization_id')),
        'student'=>$self || (bool)array_filter($allowed, static fn(array $row): bool => (bool)$row['roster']),
        'manage_account'=>$canProvision && count($allowed) === count($linked) && ($self || $allowed || $availableUnassigned)];
}

function campusops_platform_save_assignments(mysqli $conn, array $admin, array $input): array
{
    $email = campusops_platform_account_email($input);
    $scope = campusops_platform_account_context($conn, $admin, $email);
    if (!$scope['manage_account'] || $email === synk_normalize_email($admin['email'])) {
        throw new SynkManagementPermissionDenied('You cannot change organization assignments for this platform account.');
    }
    $target = synk_management_query($conn, "SELECT platform_admin_id FROM campusops_platform_admins WHERE email=? AND status='ACTIVE' FOR UPDATE",
        's', [$email])[0] ?? null;
    if (!$target) throw new DomainException('Grant Platform Administrator access before assigning organizations.');
    $value = $input['organization_ids'] ?? null;
    if (!is_string($value) || strlen($value)>10000) throw new DomainException('Choose valid organizations.');
    $ids = [];
    foreach ($value === '' ? [] : explode(',', $value) as $id) {
        $ids[] = campusops_platform_require_organization($conn, $admin,
            campusops_platform_id(['id'=>$id], 'id', 'Choose a valid organization.'), true);
    }
    $ids = array_unique($ids);
    $targetId = (int)$target['platform_admin_id'];
    $previous = array_map('intval', array_column(synk_management_query($conn,
        'SELECT organization_id FROM campusops_platform_assignments WHERE platform_admin_id=? FOR UPDATE',
        'i', [$targetId]), 'organization_id'));
    foreach (array_diff($previous,$ids) as $id) {
        campusops_platform_require_organization($conn, $admin, $id, true);
        campusops_platform_assignment_change($conn, (int)$admin['platform_admin_id'], $targetId, $id, false);
    }
    foreach (array_diff($ids,$previous) as $id) {
        campusops_platform_assignment_change($conn, (int)$admin['platform_admin_id'], $targetId, $id, true);
    }
    return ['email'=>$email, 'message'=>'Platform organization assignments saved.'];
}
