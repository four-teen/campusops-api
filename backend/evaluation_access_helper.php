<?php

function synk_evaluation_is_current(array $term, array $current): bool
{
    return (int)$term['ay_id'] === (int)$current['ay_id'] && (int)$term['semester'] === (int)$current['semester'];
}

function synk_evaluation_owner_sql(mysqli $conn, string $alias, int $collegeId): string
{
    return $alias . '.college_id=' . $collegeId;
}
