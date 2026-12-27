<?php
require_once __DIR__ . '/platform_accounts.php';

// These operations run in the platform API transaction with foreign keys enabled.
function campusops_platform_delete_organization(mysqli $conn, array $admin, array $input): array
{
    if (!campusops_platform_can_provision($conn, $admin)) {
        throw new SynkManagementPermissionDenied('Organization deletion requires platform provisioning access.');
    }
    $id = campusops_platform_id($input, 'organization_id', 'Choose an organization.');
    campusops_platform_organization($conn, $id, true);
    $assignments = synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_assignments
        WHERE organization_id=? FOR UPDATE', 'i', [$id]);
    if ($assignments) campusops_platform_require_organization($conn, $admin, $id, true);
    $actorId = (int)$admin['platform_admin_id'];
    if (synk_management_query($conn, 'SELECT event_id FROM tbl_management_attendance_events WHERE organization_id=? LIMIT 1',
        'i', [$id])) {
        throw new SynkManagementConflict('This organization has attendance records. Deactivate it to keep those records.');
    }

    // A new record always has a creation entry and an automatic assignment to its creator.
    // Remove only those setup entries with the record. Keep subsequent activity intact.
    $created = synk_management_query($conn, "SELECT platform_admin_id FROM campusops_platform_audit
        WHERE organization_id=? AND action='CREATED' FOR UPDATE", 'i', [$id]);
    $creatorId = count($created) === 1 ? (int)$created[0]['platform_admin_id'] : 0;
    if ($creatorId) {
        $assignmentHistory = synk_management_query($conn, 'SELECT audit_id,actor_id,platform_admin_id,assigned
            FROM campusops_platform_assignment_audit WHERE organization_id=? FOR UPDATE', 'i', [$id]);
        $initial = $assignmentHistory[0] ?? null;
        synk_management_execute($conn, "DELETE FROM campusops_platform_audit
            WHERE organization_id=? AND platform_admin_id=? AND action='CREATED'", 'ii', [$id,$creatorId]);
        if (count($assignmentHistory) === 1 && (int)$initial['actor_id'] === $creatorId
            && (int)$initial['platform_admin_id'] === $creatorId && (int)$initial['assigned'] === 1) {
            synk_management_execute($conn, 'DELETE FROM campusops_platform_assignment_audit WHERE audit_id=?',
                's', [(string)$initial['audit_id']]);
        }
    }
    // Other administrators' assignments and any remaining activity will block the final DELETE.
    synk_management_execute($conn, 'DELETE FROM campusops_platform_assignments
        WHERE organization_id=? AND platform_admin_id=?', 'ii', [$id,$actorId]);
    synk_management_execute($conn, 'DELETE FROM tbl_management_period_settings WHERE organization_id=?', 'i', [$id]);
    try {
        synk_management_execute($conn, 'DELETE FROM tbl_management_organizations WHERE organization_id=?', 'i', [$id]);
    } catch (SynkManagementConflict $error) {
        $message = $assignments
            ? 'This organization has linked assignments, accounts, activities, or history. Review the links or deactivate the organization.'
            : 'This organization has linked accounts, activities, or history that must be kept.';
        throw new SynkManagementConflict($message, 0, $error);
    }
    return ['message'=>'Organization deleted.'];
}

function campusops_platform_staff_history_exists(mysqli $conn, int $id): bool
{
    // These actor references are used in record history even where there is no foreign key.
    $actorFields = [
        'tbl_management_payments'=>['recorded_by'],
        'tbl_management_payment_reversals'=>['recorded_by'],
        'tbl_management_attendance_events'=>['opened_by','closed_by'],
        'tbl_management_attendance_logs'=>['recorded_by'],
        'tbl_management_attendance_corrections'=>['recorded_by'],
        'tbl_management_attendance_audit'=>['recorded_by'],
        'tbl_management_exemptions'=>['recorded_by'],
        'tbl_management_exemption_audit'=>['actor_user_id'],
        'tbl_management_officer_audit'=>['actor_user_id'],
        'tbl_management_officers'=>['supervisor_user_id'],
        'tbl_management_period_settings'=>['updated_by'],
        'tbl_management_student_permits'=>['released_by','returned_by'],
        'tbl_management_student_violations'=>['recorded_by'],
    ];
    foreach ($actorFields as $table => $fields) {
        $condition = implode('=? OR ', $fields) . '=?';
        if (synk_management_query($conn, "SELECT 1 FROM $table WHERE $condition LIMIT 1",
            str_repeat('i', count($fields)), array_fill(0, count($fields), $id))) return true;
    }
    return false;
}

function campusops_platform_delete_account(mysqli $conn, array $admin, array $input): array
{
    $email = campusops_platform_account_email($input);
    if ($email === synk_normalize_email($admin['email'])) {
        throw new SynkManagementPermissionDenied('You cannot delete the account you are signed in with.');
    }
    if (!campusops_platform_account_context($conn, $admin, $email)['manage_account']) {
        throw new SynkManagementPermissionDenied('Deleting an account requires provisioning access to all of its organizations.');
    }
    $grant = synk_management_query($conn, 'SELECT platform_admin_id FROM campusops_platform_admins WHERE email=? FOR UPDATE',
        's', [$email])[0] ?? null;
    $staff = synk_management_query($conn, "SELECT user_id FROM tbl_useraccount WHERE email=? AND role='management' FOR UPDATE",
        's', [$email])[0] ?? null;
    if (!$grant && !$staff) throw new DomainException('No administrative account can be deleted for this email. Student records are kept.');
    if ($grant && campusops_platform_can_provision($conn, $grant)) {
        throw new SynkManagementPermissionDenied('Platform provisioner accounts cannot be deleted here.');
    }
    try {
        if ($staff) {
            $id = (int)$staff['user_id'];
            if (campusops_platform_staff_history_exists($conn, $id)) {
                throw new SynkManagementConflict('This account is referenced by organization records. Deactivate the account to keep its history.');
            }
            synk_management_execute($conn, 'DELETE FROM tbl_management_officers WHERE user_id=?', 'i', [$id]);
            synk_management_execute($conn, 'DELETE FROM tbl_useraccount_faculty_links WHERE user_id=?', 'i', [$id]);
            synk_management_execute($conn, 'DELETE FROM tbl_useraccount WHERE user_id=?', 'i', [$id]);
        }
        if ($grant) {
            $id = (int)$grant['platform_admin_id'];
            synk_management_execute($conn, 'DELETE FROM campusops_platform_admins WHERE platform_admin_id=?', 'i', [$id]);
        }
    } catch (SynkManagementConflict $error) {
        throw new SynkManagementConflict('This account has linked assignments or history. Deactivate the account to keep those records.', 0, $error);
    }
    // Leave a student profile and its attendance setting alone when the email is shared.
    if (!campusops_student_account($conn, $email)) {
        synk_management_execute($conn, 'DELETE FROM campusops_account_profiles WHERE email=?', 's', [$email]);
    }
    return ['message'=>'Administrative account deleted.'];
}
