<?php
require_once __DIR__ . '/account_access.php';
require_once __DIR__ . '/platform_organizations.php';

function campusops_platform_account_email(array $input): string
{
    $email = synk_normalize_email(campusops_platform_text($input, 'email', 254, 'Enter an email address.'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new DomainException('Enter a valid email address.');
    return $email;
}

function campusops_platform_account_list(mysqli $conn, array $admin, array $input): array
{
    $search = $input['search'] ?? '';
    if (!is_string($search) || !mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 254) {
        throw new DomainException('Search with a name or email up to 254 characters.');
    }
    $page = array_key_exists('page', $input) ? campusops_platform_id($input, 'page', 'Choose a valid page.') : 1;
    if ($page > 1000) throw new DomainException('Narrow the search to see more accounts.');
    $role = $input['role'] ?? '';
    $status = $input['status'] ?? '';
    if (!in_array($role, ['', 'platform','organization','officer','student'], true)
        || !in_array($status, ['', 'ACTIVE','INACTIVE'], true)) {
        throw new DomainException('Choose a valid role and account status.');
    }
    $adminId = (int)$admin['platform_admin_id'];
    $provisioner = (int)campusops_platform_can_provision($conn, $admin);
    $scopesSql = campusops_platform_account_scope_sql();
    $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)) . '%';
    $includeStudents = trim($search) !== '' || $role === 'student';
    $studentSql = $includeStudents ? "
        UNION
        SELECT LOWER(TRIM(s.email_address))
        FROM tbl_student_management s WHERE s.email_address LIKE ? ESCAPE '!'
            OR CONCAT_WS(' ',s.first_name,s.last_name) LIKE ? ESCAPE '!'" : '';

    $projection = "SELECT accounts.email,COALESCE(NULLIF(profile.display_name,''),NULLIF(u.username,''),students.name,SUBSTRING_INDEX(accounts.email,'@',1)) AS name,
            COALESCE(profile.status,'ACTIVE') AS account_status,
            p.status='ACTIVE' AND (p.platform_admin_id=$adminId OR platform_shared.platform_admin_id IS NOT NULL
                OR ($provisioner=1 AND COALESCE(scopes.total_scope,0)=0)) AS platform,
            staff_scope.platform_admin_id IS NOT NULL AND o.officer_id IS NULL AS organization,
            staff_scope.platform_admin_id IS NOT NULL AND o.officer_id IS NOT NULL AS officer,
            COALESCE(students.matches=1 AND SUBSTRING_INDEX(accounts.email,'@',-1)=?
                AND (scopes.shared_roster=1 OR p.platform_admin_id=$adminId),0) AS student,
            $provisioner=1 AND COALESCE(scopes.total_scope,0)=COALESCE(scopes.shared_scope,0) AS manage_account,
            $provisioner=1 AND COALESCE(scopes.total_scope,0)=COALESCE(scopes.shared_scope,0)
                AND (u.user_id IS NOT NULL OR p.platform_admin_id IS NOT NULL)
                AND COALESCE(p.platform_admin_id,0)<>$adminId
                AND provisioned.platform_admin_id IS NULL AS delete_account,
            CASE WHEN staff_scope.platform_admin_id IS NOT NULL THEN COALESCE(NULLIF(sp.display_name,''),supervisor.username) END AS assigned_by
        FROM (
            SELECT email FROM campusops_platform_admins WHERE email LIKE ? ESCAPE '!'
            UNION
            SELECT LOWER(TRIM(u.email)) FROM tbl_useraccount u
            WHERE u.role='management' AND (u.email LIKE ? ESCAPE '!' OR u.username LIKE ? ESCAPE '!')
            UNION
            SELECT email FROM campusops_account_profiles WHERE email LIKE ? ESCAPE '!' OR display_name LIKE ? ESCAPE '!'
            $studentSql
        ) accounts
        LEFT JOIN campusops_account_profiles profile ON profile.email=accounts.email
        LEFT JOIN campusops_platform_admins p ON p.email=accounts.email
        LEFT JOIN campusops_platform_provisioners provisioned ON provisioned.platform_admin_id=p.platform_admin_id
        LEFT JOIN tbl_useraccount u ON u.email=accounts.email AND u.role='management'
        LEFT JOIN tbl_management_officers o ON o.user_id=u.user_id
        LEFT JOIN campusops_platform_assignments staff_scope ON staff_scope.organization_id=u.management_organization_id
            AND staff_scope.platform_admin_id=$adminId
        LEFT JOIN (
            SELECT DISTINCT other.platform_admin_id FROM campusops_platform_assignments other
            JOIN campusops_platform_assignments own ON own.organization_id=other.organization_id
            WHERE own.platform_admin_id=$adminId
        ) platform_shared ON platform_shared.platform_admin_id=p.platform_admin_id
        LEFT JOIN (
            SELECT linked.email,COUNT(DISTINCT linked.organization_id) AS total_scope,
                COUNT(DISTINCT CASE WHEN own.platform_admin_id IS NOT NULL THEN linked.organization_id END) AS shared_scope,
                MAX(linked.roster=1 AND own.platform_admin_id IS NOT NULL) AS shared_roster
            FROM ($scopesSql) linked LEFT JOIN campusops_platform_assignments own
            ON own.organization_id=linked.organization_id AND own.platform_admin_id=$adminId GROUP BY linked.email
        ) scopes ON scopes.email=accounts.email
        LEFT JOIN tbl_useraccount supervisor ON supervisor.user_id=o.supervisor_user_id
        LEFT JOIN campusops_account_profiles sp ON sp.email=supervisor.email
        LEFT JOIN (
            SELECT LOWER(TRIM(email_address)) AS email, COUNT(*) AS matches,
                MIN(NULLIF(TRIM(CONCAT_WS(' ',first_name,last_name)),'')) AS name
            FROM tbl_student_management WHERE email_address IS NOT NULL AND email_address<>''
            GROUP BY LOWER(TRIM(email_address))
        ) students ON students.email=accounts.email
        WHERE accounts.email IS NOT NULL AND accounts.email<>''
            AND (p.platform_admin_id=$adminId OR scopes.shared_scope>0 OR (
                $provisioner=1 AND COALESCE(scopes.total_scope,0)=0 AND p.platform_admin_id IS NOT NULL
                AND EXISTS (SELECT 1 FROM campusops_account_audit a WHERE a.platform_admin_id=$adminId
                    AND a.account_email=accounts.email AND a.account_role='PLATFORM' AND a.access_enabled=1)
            ))";
    $sql = "SELECT * FROM ($projection) records WHERE 1=1";
    $parameters = [synk_auth_settings()['allowed_domain'], ...array_fill(0, $includeStudents ? 7 : 5, $pattern)];
    if ($role !== '') $sql .= " AND records.`$role`=1";
    if ($status !== '') {
        $sql .= ' AND records.account_status=?';
        $parameters[] = $status;
    }
    $sql .= ' ORDER BY platform DESC,organization DESC,officer DESC,email LIMIT 31 OFFSET ?';
    $parameters[] = ($page - 1) * 30;
    $accounts = synk_management_query($conn, $sql, str_repeat('s', count($parameters)-1) . 'i', $parameters);
    $rows = array_slice($accounts, 0, 30);
    if ($rows) {
        $emails = array_column($rows, 'email');
        $params = implode(',', array_fill(0, count($emails), '?'));
        $assignments = synk_management_query($conn, "SELECT assigned.email,o.organization_id,o.organization_name,assigned.kind
            FROM (
                SELECT p.email,a.organization_id,'platform' AS kind FROM campusops_platform_assignments a
                JOIN campusops_platform_admins p ON p.platform_admin_id=a.platform_admin_id
                UNION ALL
                SELECT LOWER(TRIM(email)),management_organization_id,'staff' FROM tbl_useraccount
                WHERE role='management' AND management_organization_id IS NOT NULL
            ) assigned JOIN campusops_platform_assignments own ON own.organization_id=assigned.organization_id
            JOIN tbl_management_organizations o ON o.organization_id=assigned.organization_id
            WHERE own.platform_admin_id=? AND assigned.email IN ($params) ORDER BY o.organization_name",
            'i' . str_repeat('s', count($emails)), [$adminId,...$emails]);
        $byEmail = [];
        foreach ($assignments as $assignment) $byEmail[$assignment['email']][] = $assignment;
        foreach ($rows as &$row) $row['assignments'] = $byEmail[$row['email']] ?? [];
    }
    return ['accounts'=>$rows, 'page'=>$page, 'has_more'=>count($accounts)>30];
}

function campusops_platform_account_detail(mysqli $conn, array $admin, array $input): array
{
    $email = campusops_platform_account_email($input);
    $context = campusops_platform_account_context($conn, $admin, $email);
    $profile = campusops_account_profile($conn, $email);
    $platform = synk_management_query($conn, 'SELECT platform_admin_id,status FROM campusops_platform_admins WHERE email=?', 's', [$email])[0] ?? null;
    $account = synk_find_useraccount_by_email($conn, $email);
    $organization = null;
    if (($account['role'] ?? '') === 'management'
        && in_array((int)$account['management_organization_id'], $context['organizations'], true)) {
        $scope = campusops_platform_organization($conn, (int)$account['management_organization_id']);
        $officer = synk_management_officer_record($conn, (int)$account['user_id']);
        $organization = [
            'name'=>$scope['organization_name'], 'campus'=>$scope['campus_name'], 'college'=>$scope['college_name'],
            'kind'=>$officer ? 'officer' : 'organization', 'enabled'=>$account['status'] === 'active',
            'available'=>synk_management_account_has_access($conn, $account),
            'officer_status'=>$officer['status'] ?? null, 'expires_on'=>$officer['expires_on'] ?? null,
            'operations'=>$officer ? synk_management_operation_summary($officer, 'can_') : null,
        ];
    }
    $studentId = $context['student'] ? campusops_student_account($conn, $email) : null;
    $studentName = $studentId ? synk_management_query($conn, "SELECT TRIM(CONCAT_WS(' ',first_name,last_name)) AS name
        FROM tbl_student_management WHERE student_id=?", 'i', [$studentId])[0]['name'] ?? '' : '';
    $self = synk_normalize_email($admin['email']) === $email;
    $assignments = $platform ? synk_management_query($conn, 'SELECT o.organization_id,o.organization_name,c.college_name,p.campus_name
        FROM campusops_platform_assignments target JOIN campusops_platform_assignments own ON own.organization_id=target.organization_id
        JOIN tbl_management_organizations o ON o.organization_id=target.organization_id
        JOIN tbl_college c ON c.college_id=o.college_id JOIN tbl_campus p ON p.campus_id=c.campus_id
        WHERE own.platform_admin_id=? AND target.platform_admin_id=? ORDER BY o.organization_name',
        'ii', [(int)$admin['platform_admin_id'],(int)$platform['platform_admin_id']]) : [];
    $audit = $context['manage_account'] || $self ? synk_management_query($conn, "SELECT changes.*,p.email AS actor FROM (
        SELECT CONCAT('ROLE-',audit_id) AS id,audit_id AS sort_id,platform_admin_id,account_role,access_enabled,NULL AS change_type,
            NULL AS detail,recorded_at FROM campusops_account_audit WHERE account_email=?
        UNION ALL
        SELECT CONCAT('PROFILE-',audit_id),audit_id,platform_admin_id,NULL,NULL,change_type,detail,recorded_at
            FROM campusops_account_profile_audit WHERE account_email=?
        UNION ALL
        SELECT CONCAT('SCOPE-',a.audit_id),a.audit_id,a.actor_id,'PLATFORM',a.assigned,'ASSIGNMENT',o.organization_name,a.recorded_at
            FROM campusops_platform_assignment_audit a
            JOIN campusops_platform_admins target ON target.platform_admin_id=a.platform_admin_id
            JOIN tbl_management_organizations o ON o.organization_id=a.organization_id
            JOIN campusops_platform_assignments own ON own.organization_id=a.organization_id
            WHERE target.email=? AND own.platform_admin_id=?
        ) changes JOIN campusops_platform_admins p ON p.platform_admin_id=changes.platform_admin_id
        ORDER BY changes.recorded_at DESC,changes.sort_id DESC,changes.id DESC LIMIT 20",
        'sssi', [$email,$email,$email,(int)$admin['platform_admin_id']]) : [];

    return ['email'=>$email, 'name'=>$profile['display_name'] ?? $account['username'] ?? $studentName,
        'account_status'=>$profile['status'] ?? 'ACTIVE', 'manage_account'=>$context['manage_account'], 'platform'=>[
        'enabled'=>($assignments || $context['manage_account'] || $self) && ($platform['status'] ?? '') === 'ACTIVE',
        'assignments'=>$assignments, 'self'=>$self,
        'eligible'=>synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain']),
    ], 'organization'=>$organization, 'student'=>$studentId ? [
        'enabled'=>!campusops_attendance_suspended($conn, $studentId),
    ] : null, 'audit'=>$audit];
}

function campusops_platform_update_account(mysqli $conn, array $admin, string $action, array $input): array
{
    $email = campusops_platform_account_email($input);
    if (!campusops_platform_account_context($conn, $admin, $email)['manage_account']) {
        throw new SynkManagementPermissionDenied('Account-wide changes require access to all of this account’s organizations.');
    }
    $grant = synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_admins WHERE email=?',
        's', [$email])[0] ?? null;
    if (!synk_find_useraccount_by_email($conn, $email)
        && !campusops_student_account($conn, $email)
        && !$grant) {
        throw new DomainException('Select an existing account before changing its details.');
    }
    if ($action === 'set_account_status') {
        $status = $input['status'] ?? '';
        if (!in_array($status, ['ACTIVE','INACTIVE'], true)) throw new DomainException('Choose an account status.');
        if ($status === 'INACTIVE' && $email === synk_normalize_email($admin['email'])) {
            throw new DomainException('Another Platform Administrator must deactivate your account.');
        }
        if ($status === 'INACTIVE' && $grant) {
            // Serialize deactivation against this administrator's privileged requests.
            synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_admins WHERE platform_admin_id=? FOR UPDATE',
                'i', [(int)$grant['platform_admin_id']]);
        }
        $isActive = $status === 'ACTIVE';
        if (campusops_account_enabled($conn, $email) === $isActive) {
            return ['email'=>$email, 'message'=>'Account already has this status.'];
        }
        $changed = synk_management_execute($conn, 'INSERT INTO campusops_account_profiles (email,status) VALUES (?,?)
            ON DUPLICATE KEY UPDATE status=?', 'sss', [$email,$status,$status]);
        $type = 'STATUS';
        $detail = $status;
        $message = $isActive ? 'Account activated.' : 'Account deactivated.';
    } else {
        $name = campusops_platform_text($input, 'display_name', 150, 'Enter a display name up to 150 characters.');
        $changed = synk_management_execute($conn, 'INSERT INTO campusops_account_profiles (email,display_name) VALUES (?,?)
            ON DUPLICATE KEY UPDATE display_name=?', 'sss', [$email,$name,$name]);
        $type = 'DETAILS';
        $detail = $name;
        $message = 'Account details saved.';
    }
    if ($changed) {
        synk_management_execute($conn, 'INSERT INTO campusops_account_profile_audit (platform_admin_id,account_email,change_type,detail)
            VALUES (?,?,?,?)', 'isss', [(int)$admin['platform_admin_id'],$email,$type,$detail]);
    }
    return ['email'=>$email, 'message'=>$message];
}

function campusops_platform_set_account_access(mysqli $conn, array $admin, array $input): array
{
    $email = campusops_platform_account_email($input);
    $role = $input['role'] ?? null;
    $setting = $input['enabled'] ?? null;
    if (!in_array($role, ['platform','organization','attendance'], true) || !in_array($setting, ['0','1'], true)) {
        throw new DomainException('Choose a role and an access setting.');
    }
    $enabled = $setting === '1';
    $context = campusops_platform_account_context($conn, $admin, $email);
    if ($role !== 'organization' && !$context['manage_account']) {
        throw new SynkManagementPermissionDenied('This change requires access to all of the account’s organizations.');
    }
    if ($role === 'platform') {
        if (!$enabled && synk_normalize_email($admin['email']) === $email) {
            throw new DomainException('Have another Platform Administrator remove your access.');
        }
        if ($enabled && !synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain'])) {
            throw new DomainException('Use a school Google email for Platform Administrator access.');
        }
        $sql = $enabled ? "INSERT INTO campusops_platform_admins (email) VALUES (?) ON DUPLICATE KEY UPDATE status='ACTIVE'"
            : "UPDATE campusops_platform_admins SET status='INACTIVE' WHERE email=? AND status='ACTIVE'";
        $changed = synk_management_execute($conn, $sql, 's', [$email]);
    } elseif ($role === 'organization') {
        $account = synk_management_query($conn, 'SELECT * FROM tbl_useraccount WHERE email=? FOR UPDATE', 's', [$email])[0] ?? null;
        if (($account['role'] ?? '') !== 'management' || empty($account['management_organization_id'])) {
            throw new DomainException('Assign a faculty supervisor in Organizations or have their supervisor grant officer access first.');
        }
        campusops_platform_require_organization($conn, $admin, (int)$account['management_organization_id'], true);
        $active = $account;
        $active['status'] = 'active';
        if ($enabled && !synk_management_officer_record($conn, (int)$account['user_id'])
            && !synk_management_faculty_supervisor($conn, $active)) {
            throw new DomainException('Organization access can only be restored for an assigned faculty supervisor or student officer.');
        }
        $status = $enabled ? 'active' : 'inactive';
        $changed = synk_management_execute($conn, 'UPDATE tbl_useraccount SET status=? WHERE user_id=? AND status<>?',
            'sis', [$status,(int)$account['user_id'],$status]);
    } else {
        if (!$context['student']) throw new SynkManagementPermissionDenied('This student account is outside your assigned rosters.');
        $studentId = campusops_student_account($conn, $email);
        if (!$studentId) throw new DomainException('The email must match exactly one school student record.');
        $sql = $enabled ? 'DELETE FROM campusops_attendance_suspensions WHERE student_id=?'
            : 'INSERT INTO campusops_attendance_suspensions (student_id) VALUES (?) ON DUPLICATE KEY UPDATE student_id=student_id';
        $changed = synk_management_execute($conn, $sql, 'i', [$studentId]);
    }

    if ($changed) {
        campusops_log_account_access($conn, (int)$admin['platform_admin_id'], $email, strtoupper($role), $enabled);
    }
    return ['message'=>$changed ? 'Role access updated.' : 'Role access is already set.', 'email'=>$email];
}
