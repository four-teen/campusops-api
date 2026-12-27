<?php
require_once __DIR__ . '/platform_accounts.php';
require_once __DIR__ . '/platform_delete.php';

if (!campusops_platform_session_present()) campusops_json(['message'=>'Sign in as a Platform Administrator.'], 401);
require __DIR__ . '/db.php';

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    campusops_json(['message'=>'Use GET or POST.'], 405);
}
if ($method === 'POST') campusops_post();

$adminId = (int)$_SESSION['platform_admin_id'];
$subject = $_SESSION['google_subject'];
if ($method === 'POST') $conn->begin_transaction();
try {
    $admin = campusops_platform_active_admin($conn, $adminId, $subject, $method === 'POST');
    if (!$admin) {
        if ($method === 'POST') $conn->rollback();
        unset($_SESSION['platform_admin_id']);
        campusops_json(['message'=>'Platform Administrator access is no longer active.', 'code'=>'platform_access_revoked'], 403);
    }

    if ($method === 'GET') {
        $data = match ($_GET['action'] ?? 'list') {
            'list' => campusops_platform_data($conn, $admin),
            'detail' => campusops_platform_detail($conn, campusops_platform_require_organization($conn, $admin,
                campusops_platform_id($_GET, 'organization_id', 'Choose an organization.'))),
            'faculty' => ['faculty'=>campusops_platform_find_faculty($conn, $admin, $_GET)],
            'accounts' => campusops_platform_account_list($conn, $admin, $_GET),
            'account' => campusops_platform_account_detail($conn, $admin, $_GET),
            default => throw new DomainException('Choose a valid platform action.'),
        };
    } else {
        $action = $_POST['action'] ?? '';
        if (!in_array($action, ['create','assign','activate','deactivate','set_account_access','set_account_status','edit_account',
            'set_assignments','delete_account','delete_organization'], true)) {
            throw new DomainException('Choose a valid platform action.');
        }
        if ($action === 'set_account_access') {
            $data = campusops_platform_set_account_access($conn, $admin, $_POST);
        } elseif (in_array($action, ['set_account_status','edit_account'], true)) {
            $data = campusops_platform_update_account($conn, $admin, $action, $_POST);
        } elseif ($action === 'set_assignments') {
            $data = campusops_platform_save_assignments($conn, $admin, $_POST);
        } elseif ($action === 'delete_account') {
            $data = campusops_platform_delete_account($conn, $admin, $_POST);
        } elseif ($action === 'delete_organization') {
            $data = campusops_platform_delete_organization($conn, $admin, $_POST);
        } elseif ($action === 'create') {
            if (!campusops_platform_can_provision($conn, $admin)) {
                throw new SynkManagementPermissionDenied('Only a platform account manager can add organizations.');
            }
            $data = campusops_platform_create_organization($conn, $adminId, $_POST);
        } else {
            $orgId = campusops_platform_id($_POST, 'organization_id', 'Choose an organization.');
            campusops_platform_require_organization($conn, $admin, $orgId, true);
            $scope = campusops_platform_organization($conn, $orgId, true);
            if ($action !== 'deactivate' && ($scope['campus_status'] !== 'active' || $scope['college_status'] !== 'active')) {
                throw new DomainException('The campus and college must be active for this action.');
            }
            $data = $action === 'assign'
                ? campusops_platform_assign_supervisor($conn, $adminId, $scope, $_POST)
                : campusops_platform_set_status($conn, $adminId, $scope, $action, $_POST);
        }
        $conn->commit();
    }
} catch (SynkManagementPermissionDenied $error) {
    if ($method === 'POST') $conn->rollback();
    campusops_json(['message'=>$error->getMessage(), 'code'=>'platform_scope_denied'], 403);
} catch (DomainException | SynkManagementConflict $error) {
    if ($method === 'POST') $conn->rollback();
    campusops_json(['message'=>$error->getMessage()], 422);
} catch (Throwable $error) {
    if ($method === 'POST') $conn->rollback();
    if ($method === 'POST' && $error instanceof mysqli_sql_exception
        && in_array($error->getCode(), [1062,1205,1213], true)) {
        campusops_json(['message'=>'Another change affected this assignment. Reload the organization and try again.'], 409);
    }
    throw $error;
}
campusops_json($data);
