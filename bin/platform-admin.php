<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../backend/auth_config.php';
require_once __DIR__ . '/../backend/platform_organizations.php';

$email = synk_normalize_email($argv[2] ?? '');
$command = $argv[1] ?? '';
$isAssignment = $command === 'assign';
if ($argc !== ($isAssignment ? 4 : 3) || !in_array($command, ['grant','revoke','provision','assign'], true)
    || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || !synk_is_allowed_email_domain($email, synk_auth_settings()['allowed_domain'])) {
    fwrite(STDERR, "Usage: php bin/platform-admin.php grant|revoke|provision <school-google-email>\n"
        . "       php bin/platform-admin.php assign <school-google-email> <organization-id>\n");
    exit(1);
}

try {
    $conn = campusops_database();
    if (in_array($command, ['provision','assign'], true)) {
        $admin = synk_management_query($conn, "SELECT platform_admin_id FROM campusops_platform_admins WHERE email=? AND status='ACTIVE'",
            's', [$email])[0] ?? null;
        if (!$admin) throw new DomainException('Grant Platform Administrator access first.');
        $id = (int)$admin['platform_admin_id'];
        if ($command === 'provision') {
            synk_management_execute($conn, 'INSERT INTO campusops_platform_provisioners (platform_admin_id)
                VALUES (?) ON DUPLICATE KEY UPDATE platform_admin_id=platform_admin_id', 'i', [$id]);
            echo "Organization provisioning enabled.\n";
        } else {
            $org = campusops_platform_id(['organization_id'=>$argv[3]], 'organization_id', 'Choose a valid organization ID.');
            $conn->begin_transaction();
            campusops_platform_organization($conn, $org, true);
            if (!synk_management_query($conn, 'SELECT organization_id FROM campusops_platform_assignments WHERE platform_admin_id=? AND organization_id=?',
                'ii', [$id,$org])) campusops_platform_assignment_change($conn, $id, $id, $org, true);
            $conn->commit();
            echo "Platform organization assignment ready.\n";
        }
        exit;
    }
    if ($command === 'grant') {
        $statement = $conn->prepare("INSERT INTO campusops_platform_admins (email) VALUES (?)
            ON DUPLICATE KEY UPDATE status='ACTIVE'");
    } else {
        $statement = $conn->prepare("UPDATE campusops_platform_admins SET status='INACTIVE' WHERE email=?");
    }
    $statement->bind_param('s', $email);
    $statement->execute();
    echo $command === 'grant' ? "Platform Administrator access granted.\n" : "Platform Administrator access revoked.\n";
} catch (Throwable $error) {
    if (isset($conn)) $conn->rollback();
    fwrite(STDERR, "Unable to update Platform Administrator access. Verify the CampusOps connection and platform schema.\n");
    exit(1);
}
