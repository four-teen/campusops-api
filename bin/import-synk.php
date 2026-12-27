<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../backend/config.php';

const MANAGEMENT_TABLES = [
    'organizations', 'events', 'event_sessions', 'contributions', 'violations', 'period_settings',
    'attendance_events', 'attendance_roster', 'attendance_logs', 'attendance_audit',
    'attendance_checkpoints', 'attendance_corrections', 'student_qr_tokens',
    'officers', 'officer_audit', 'student_violations', 'payments', 'payment_items',
    'exemption_lists', 'exemption_list_members', 'exemptions', 'exemption_audit',
    'payment_reversals', 'payment_reversal_items', 'student_permits',
];

function columns(mysqli $db, string $table): array
{
    return array_column($db->query("SHOW COLUMNS FROM {$table}")->fetch_all(MYSQLI_ASSOC), 'Field');
}

function put(mysqli $target, string $table, mysqli_result $rows, bool $upsert): int
{
    $fields = array_column($rows->fetch_fields(), 'name');
    $list = implode(',', $fields);
    $slots = implode(',', array_fill(0, count($fields), '?'));
    $update = $upsert ? ' ON DUPLICATE KEY UPDATE ' . implode(',', array_map(
        static fn(string $field): string => "{$field}=VALUES({$field})", $fields
    )) : '';
    $insert = $target->prepare("INSERT INTO {$table} ({$list}) VALUES ({$slots}){$update}");
    $count = 0;
    while ($row = $rows->fetch_row()) {
        $insert->execute($row);
        $count++;
    }
    return $count;
}

function copy_table(mysqli $source, mysqli $target, string $table, string $filter = '', bool $upsert = false): void
{
    $fields = columns($target, $table);
    $list = implode(',', $fields);
    $rows = $source->query("SELECT {$list} FROM {$table} {$filter}", MYSQLI_USE_RESULT);
    printf("%-48s %d\n", $table, put($target, $table, $rows, $upsert));
}

// The login-only installation populated these rows before the first full copy.
// Allow only matching identities and settings. The source supplies the original audit dates.
function check_login_bootstrap(mysqli $source, mysqli $target): void
{
    $markers = $target->query('SELECT import_name FROM campusops_imports FOR UPDATE')->fetch_all(MYSQLI_NUM);
    if ($markers !== [['local-login-bootstrap']]) {
        throw new RuntimeException('Expected a login-only CampusOps installation with no other imports.');
    }
    $tables = [
        'tbl_campus' => [], 'tbl_college' => [], 'tbl_academic_years' => [], 'tbl_academic_settings' => [],
        'tbl_faculty' => [], 'tbl_useraccount_faculty_links' => [],
        'tbl_management_organizations' => ['created_at', 'updated_at'],
        'tbl_management_period_settings' => ['updated_at', 'updated_by'],
    ];
    foreach ($tables as $table => $omit) {
        $fields = implode(',', array_diff(columns($target, $table), $omit));
        $keys = array_column($target->query("SHOW INDEX FROM {$table} WHERE Key_name='PRIMARY'")->fetch_all(MYSQLI_ASSOC), 'Column_name');
        $where = implode(' AND ', array_map(static fn($key) => "{$key}=?", $keys));
        $match = $source->prepare("SELECT {$fields} FROM {$table} WHERE {$where}");
        $existing = $target->query("SELECT {$fields} FROM {$table} FOR UPDATE");
        while ($row = $existing->fetch_assoc()) {
            $match->execute(array_map(static fn($key) => $row[$key], $keys));
            $original = $match->get_result()->fetch_assoc();
            // Prepared MySQL reads return native numbers, regular queries return strings.
            if (!$original || array_map('strval', $original) !== array_map('strval', $row)) {
                throw new RuntimeException("CampusOps has different {$table} records. Review before importing.");
            }
        }
    }
}

function directory(mysqli $source, mysqli $target, bool $syncTerm): void
{
    foreach (['tbl_campus','tbl_college','tbl_academic_years','tbl_program','tbl_sections','tbl_faculty','tbl_student_management'] as $table) {
        copy_table($source, $target, $table, '', true);
    }
    if ($syncTerm) {
        $result = $source->query('SELECT 1 AS setting_id,current_ay_id,current_semester FROM tbl_academic_settings ORDER BY setting_id LIMIT 1');
        if ($result->num_rows !== 1) throw new RuntimeException('The source academic period is missing.');
        put($target, 'tbl_academic_settings', $result, true);
    }
    $target->query('UPDATE tbl_student_management_enrolled_subjects SET is_active=0 WHERE is_active=1');
    copy_table($source, $target, 'tbl_student_management_enrolled_subjects', '', true);
    $target->query('DELETE FROM tbl_student_class_clear_history');
    $history = $source->query('SELECT DISTINCT student_id,college_id,campus_id,program_id,ay_id,semester,directory_retained
        FROM tbl_student_class_clear_history WHERE directory_retained=1', MYSQLI_USE_RESULT);
    put($target, 'tbl_student_class_clear_history', $history, false);
    $target->query('DELETE FROM tbl_enrollment_headers');
    $approved = $source->query("SELECT student_id,student_number,college_id,campus_id,program_id,section_id,ay_id,semester,
        workflow_status,approved_by,approved_at FROM tbl_enrollment_headers WHERE workflow_status='approved'", MYSQLI_USE_RESULT);
    put($target, 'tbl_enrollment_headers', $approved, false);
    $target->query('DELETE FROM tbl_student_faculty_evaluations');
    $evaluations = $source->query("SELECT DISTINCT college_id,student_id,faculty_id,ay_id,semester,'submitted' AS submission_status
        FROM tbl_student_faculty_evaluations WHERE submission_status='submitted' AND college_id>0
        UNION DISTINCT
        SELECT MIN(es.college_id),e.student_id,e.faculty_id,e.ay_id,e.semester,'submitted'
        FROM tbl_student_faculty_evaluations e
        JOIN tbl_student_management_enrolled_subjects es
          ON es.student_id=e.student_id AND es.faculty_id=e.faculty_id AND es.ay_id=e.ay_id AND es.semester=e.semester
        JOIN tbl_college c ON c.college_id=es.college_id AND c.campus_id=es.campus_id
        WHERE e.submission_status='submitted' AND COALESCE(e.college_id,0)=0
        GROUP BY e.student_id,e.faculty_id,e.ay_id,e.semester HAVING COUNT(DISTINCT es.college_id)=1", MYSQLI_USE_RESULT);
    put($target, 'tbl_student_faculty_evaluations', $evaluations, false);
}

function copy_accounts(mysqli $source, mysqli $target, bool $completeBootstrap): void
{
    $roleRows = $source->query("SELECT user_id,
        MAX(role='management' AND status='active') AS management, MAX(role='admin' AND status='active') AS administrator
        FROM tbl_useraccount_roles GROUP BY user_id")->fetch_all(MYSQLI_ASSOC);
    $roles = array_column($roleRows, null, 'user_id');
    $actorIds = [];
    $actorFields = [
        'officers' => ['user_id','supervisor_user_id'], 'officer_audit' => ['actor_user_id'],
        'exemptions' => ['recorded_by'], 'exemption_audit' => ['actor_user_id'],
        'period_settings' => ['updated_by'], 'attendance_events' => ['opened_by','closed_by'],
        'attendance_logs' => ['recorded_by'], 'attendance_audit' => ['recorded_by'],
        'attendance_corrections' => ['recorded_by'], 'student_violations' => ['recorded_by'],
        'payments' => ['recorded_by'], 'payment_reversals' => ['recorded_by'],
        'student_permits' => ['released_by','returned_by'],
    ];
    foreach ($actorFields as $table => $fields) {
        $list = implode(',', $fields);
        $rows = $source->query("SELECT DISTINCT {$list} FROM tbl_management_{$table}");
        while ($row = $rows->fetch_row()) {
            foreach ($row as $id) if ((int)$id > 0) $actorIds[(int)$id] = true;
        }
    }
    $users = $source->query("SELECT user_id,username,email,role,status,google_sub,google_email_verified,
        management_college_id,management_organization_id FROM tbl_useraccount", MYSQLI_USE_RESULT);
    $fields = 'user_id,username,email,role,status,auth_provider,google_sub,google_email_verified,management_college_id,management_organization_id,can_administer';
    $existing = [];
    if ($completeBootstrap) {
        $staff = $target->query("SELECT {$fields} FROM tbl_useraccount FOR UPDATE");
        while ($row = $staff->fetch_row()) $existing[(int)$row[0]] = $row;
    }
    $insert = $target->prepare("INSERT INTO tbl_useraccount ({$fields}) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $managers = [];
    while ($user = $users->fetch_assoc()) {
        $id = (int)$user['user_id'];
        $role = $roles[$id] ?? ['management' => $user['role'] === 'management', 'administrator' => $user['role'] === 'admin'];
        $manager = $role['management'] && (int)$user['management_college_id'] > 0 && (int)$user['management_organization_id'] > 0;
        if (!$manager && !isset($actorIds[$id])) continue;
        if ($manager) $managers[] = $id;
        $values = [
            $id, $user['username'], $manager ? strtolower(trim($user['email'])) : "actor-{$id}@campusops.invalid",
            $manager ? 'management' : 'archived', $manager && $user['status'] === 'active' ? 'active' : 'inactive', 'google',
            $manager && $user['google_sub'] ? $user['google_sub'] : null, (int)($manager && $user['google_email_verified']),
            $manager ? $user['management_college_id'] : null, $manager ? $user['management_organization_id'] : null,
            (int)($manager && $role['administrator']),
        ];
        if (isset($existing[$id])) {
            if (!$manager || array_map('strval', $values) !== array_map('strval', $existing[$id])) {
                throw new RuntimeException('A CampusOps login or assignment differs from the source.');
            }
            unset($existing[$id]);
            continue; // Keep CampusOps login history and Google binding intact.
        }
        $insert->execute($values);
    }
    if ($existing) throw new RuntimeException('One or more CampusOps logins have no matching Management assignment.');
    if ($managers) {
        copy_table($source, $target, 'tbl_useraccount_faculty_links', 'WHERE user_id IN (' . implode(',', $managers) . ')', $completeBootstrap);
    }
    printf("Management accounts: %d\n", count($managers));
}

$mode = $argv[1] ?? '';
$options = array_slice($argv, 2);
$dryRun = in_array('--dry-run', $options, true);
$completeBootstrap = in_array('--complete-bootstrap', $options, true);
if (!in_array($mode, ['cutover','roster'], true) || array_diff($options, ['--dry-run','--sync-academic-term','--complete-bootstrap'])
    || ($completeBootstrap && $mode !== 'cutover')) {
    fwrite(STDERR, "Usage: php bin/import-synk.php cutover|roster [--dry-run] [--sync-academic-term] [--complete-bootstrap]\n");
    exit(1);
}

try {
    if (in_array(strtolower(campusops_config('CAMPUSOPS_SYNK_DB_NAME')), ['campusops_db', 'campusops'], true)) {
        throw new RuntimeException('The Synk source must use a separate database name.');
    }
    $target = campusops_database();
    $source = campusops_database('CAMPUSOPS_SYNK_DB_');
    $target->query("SELECT GET_LOCK('campusops-synk-import', 10) AS acquired")->fetch_assoc()['acquired'] == 1
        || throw new RuntimeException('Another import is running.');
    $source->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $source->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $target->begin_transaction();
    $cutover = $mode === 'cutover';
    if ($cutover) {
        $empty = array_map(static fn($name) => "tbl_management_{$name}", MANAGEMENT_TABLES);
        if ($completeBootstrap) {
            check_login_bootstrap($source, $target);
            $empty = array_diff($empty, ['tbl_management_organizations','tbl_management_period_settings']);
            array_push($empty, 'tbl_program', 'tbl_sections', 'tbl_student_management', 'tbl_student_management_enrolled_subjects',
                'tbl_student_class_clear_history', 'tbl_enrollment_headers', 'tbl_student_faculty_evaluations', 'student_google_identities');
        } else {
            $empty[] = 'tbl_useraccount';
        }
        foreach ($empty as $table) {
            if ($target->query("SELECT 1 FROM {$table} LIMIT 1 FOR UPDATE")->num_rows) {
                throw new RuntimeException("Management cutover requires an empty destination. {$table} already contains records.");
            }
        }
    }
    directory($source, $target, $cutover || in_array('--sync-academic-term', $options, true));
    if ($cutover) {
        copy_table($source, $target, 'tbl_management_organizations', '', $completeBootstrap);
        copy_accounts($source, $target, $completeBootstrap);
        foreach (array_slice(MANAGEMENT_TABLES, 1) as $table) {
            // Only native Management definitions belong to the new financial calendar.
            // Some local snapshots still contain the cancelled catalog import.
            $filter = match ($table) {
                'events', 'contributions' => 'WHERE source_table IS NULL',
                'event_sessions' => 'WHERE source_table IS NULL AND event_id IN
                    (SELECT event_id FROM tbl_management_events WHERE source_table IS NULL)',
                default => '',
            };
            copy_table($source, $target, "tbl_management_{$table}", $filter, $completeBootstrap && $table === 'period_settings');
        }
    }
    $audit = $target->prepare('INSERT INTO campusops_imports (import_name) VALUES (?) ON DUPLICATE KEY UPDATE imported_at=NOW()');
    $audit->execute([$mode]);
    if ($dryRun) {
        $target->rollback();
        echo "Dry run passed. CampusOps changes were rolled back.\n";
    } else {
        $target->commit();
        echo "CampusOps import committed.\n";
    }
} catch (Throwable $error) {
    if (isset($target)) $target->rollback();
    fwrite(STDERR, "Import failed: {$error->getMessage()}\n");
    exit(1);
}
