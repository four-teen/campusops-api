<?php
require_once __DIR__ . '/config.php';

function synk_student_profile_image_path(int $studentId): string
{
    $root = campusops_config('CAMPUSOPS_STUDENT_PHOTOS', dirname(__DIR__) . '/storage/student-profile');
    return $root . '/student_' . $studentId . '.jpg';
}

function synk_student_profile_image_url(int $studentId): string
{
    return $studentId > 0 && is_file(synk_student_profile_image_path($studentId))
        ? '/management/student-avatar.php?id=' . $studentId : '';
}
