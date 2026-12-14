<?php
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/management_portal_helper.php';
require_once __DIR__ . '/../backend/college_dean_students_helper.php';
require_once __DIR__ . '/../backend/management_student_avatar_helper.php';

$scope = synk_management_require_scope($conn, true);
$permissions = synk_management_permissions($conn, $scope);
$studentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$allowed = synk_management_operation_allowed($permissions, 'student_records') || $permissions['attendance'] || $permissions['manage_events'];
$source = null;
if ($allowed && $studentId) {
    $membership = synk_dean_students_source($scope, [], $conn);
    if (synk_management_query($conn, 'SELECT s.student_id ' . $membership['sql'] . ' AND s.student_id=? LIMIT 1',
        $membership['types'] . 'i', array_merge($membership['params'], [$studentId]))) {
        $source = synk_management_student_avatar_source($studentId);
    }
}
header('Cache-Control: no-store');
if (!$source || !function_exists('imagecreatefromjpeg')) {
    http_response_code(404);
    exit;
}

$etag = '"' . $studentId . '-' . $source['version'] . '"';
$notModified = ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag;
if (!$notModified) {
    $original = @imagecreatefromjpeg($source['path']);
    if (!$original) {
        http_response_code(404);
        exit;
    }

    $width = imagesx($original);
    $height = imagesy($original);
    $crop = min($width, $height);
    $size = min($crop, SYNK_MANAGEMENT_STUDENT_AVATAR_SIZE);
    $avatar = imagecreatetruecolor($size, $size);
    if (!$avatar || !imagecopyresampled($avatar, $original, 0, 0, intdiv($width - $crop, 2), intdiv($height - $crop, 2), $size, $size, $crop, $crop)) {
        http_response_code(503);
        exit;
    }
}

header('ETag: ' . $etag);
if ($notModified) {
    http_response_code(304);
    exit;
}

header('Content-Type: image/jpeg');
header('X-Content-Type-Options: nosniff');
imagejpeg($avatar, null, 80);
