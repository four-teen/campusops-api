<?php
require_once __DIR__ . '/../backend/config.php';

try {
    $conn = campusops_database();
    foreach (['directory.sql', 'management.sql', 'platform.sql'] as $file) {
        $conn->multi_query(file_get_contents(__DIR__ . '/../db/' . $file));
        do {
            $result = $conn->store_result();
            if ($result) $result->free();
        } while ($conn->more_results() && $conn->next_result());
    }
    echo "CampusOps schema is ready.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Installation failed: {$error->getMessage()}\n");
    exit(1);
}
