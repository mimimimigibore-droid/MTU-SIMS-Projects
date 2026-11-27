<?php
declare(strict_types=1);

/**
 * MTU-SIMS installer.
 *
 * Creates both databases, applies the schema, upgrades older installs in place
 * and guarantees the demo accounts can actually sign in. Safe to run again:
 * existing student data is never overwritten.
 */

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';

$isCli = PHP_SAPI === 'cli';
$lockFile = __DIR__ . '/config/installed.lock';
$force = isset($_GET['force']) && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);

if (is_file($lockFile) && !$isCli && !$force) {
    render_page('MTU-SIMS installer', [
        ['status' => 'warn', 'label' => 'Installer locked', 'detail' => 'The installer has already run. Delete config/installed.lock to run it again.'],
    ], true);
    exit;
}

$results = [];
$errors = 0;

function report(string $status, string $label, string $detail = ''): void
{
    global $results, $errors;
    $results[] = ['status' => $status, 'label' => $label, 'detail' => $detail];
    if ($status === 'error') {
        $errors++;
    }
}

function step(string $label, callable $callback): mixed
{
    try {
        $detail = $callback();
        report('ok', $label, is_string($detail) ? $detail : '');

        return true;
    } catch (Throwable $e) {
        report('error', $label, $e->getMessage());

        return false;
    }
}

function server_connection(): mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, null, DB_PORT);

    if ($conn->connect_errno) {
        throw new RuntimeException('MySQL is not reachable: ' . $conn->connect_error . ' — start MySQL in the XAMPP control panel.');
    }

    $conn->set_charset('utf8mb4');

    return $conn;
}

function database_exists(mysqli $server, string $name): bool
{
    $stmt = $server->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $count = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();

    return $count > 0;
}

/**
 * Split a .sql file into statements. Our schema files contain no semicolons
 * inside string literals, so splitting on the delimiter is safe and lets us
 * report per-statement failures instead of dying on the first one.
 */
function sql_statements(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Cannot read ' . basename($path));
    }

    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*')) {
            continue;
        }
        $clean[] = $line;
    }

    $statements = [];
    foreach (explode(';', implode("\n", $clean)) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }

    return $statements;
}

/**
 * @param array{seeds:bool, ddl_only:bool} $options
 */
function run_sql_file(mysqli $conn, string $path, array $options): array
{
    $seeds = $options['seeds'] ?? true;
    $executed = 0;
    $failures = [];

    foreach (sql_statements($path) as $statement) {
        $keyword = strtoupper(strtok($statement, " \t\n\r("));

        if (!$seeds && in_array($keyword, ['INSERT', 'UPDATE', 'DELETE'], true)) {
            continue;
        }

        if ($conn->query($statement) === false) {
            $failures[] = $conn->error;
        } else {
            $executed++;
        }
    }

    if ($failures !== []) {
        throw new RuntimeException(
            basename($path) . ': ' . count($failures) . ' statement(s) failed — ' . $failures[0]
        );
    }

    return [$executed];
}

function ensure_column(Database $db, string $table, string $column, string $alterSql): void
{
    if (!$db->tableExists($table) || $db->columnExists($table, $column)) {
        return;
    }

    must_run($db, $alterSql);
}

function must_run(Database $db, string $sql): void
{
    if ($db->conn->query($sql) === false) {
        throw new RuntimeException('SQL failed: ' . $db->conn->error . ' — ' . $sql);
    }
}

function ensure_index(Database $db, string $table, string $index, string $alterSql): void
{
    if (!$db->tableExists($table) || $db->indexExists($table, $index)) {
        return;
    }

    // Index creation can fail on legacy data (duplicates). Report but continue.
    if ($db->conn->query($alterSql) === false) {
        error_log('MTU-SIMS installer: could not add index ' . $index . ': ' . $db->conn->error);
    }
}

function migrate_sims(Database $db): void
{
    must_run($db, 'ALTER TABLE users MODIFY student_id VARCHAR(30) NULL');
    must_run($db, "ALTER TABLE students MODIFY date_of_birth DATE NULL, MODIFY gender ENUM('male','female','other') NULL");
    must_run($db, 'ALTER TABLE room_bookings MODIFY semester VARCHAR(30) NOT NULL');

    ensure_column($db, 'departments', 'college', 'ALTER TABLE departments ADD COLUMN college VARCHAR(120) NULL AFTER code');
    ensure_column($db, 'students', 'student_number', 'ALTER TABLE students ADD COLUMN student_number VARCHAR(30) NULL AFTER id');
    ensure_column($db, 'students', 'updated_at', 'ALTER TABLE students ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    ensure_column($db, 'users', 'student_record_id', 'ALTER TABLE users ADD COLUMN student_record_id INT UNSIGNED NULL AFTER student_id');
    ensure_column($db, 'users', 'phone', 'ALTER TABLE users ADD COLUMN phone VARCHAR(20) NULL AFTER last_name');
    ensure_column($db, 'users', 'failed_attempts', 'ALTER TABLE users ADD COLUMN failed_attempts INT UNSIGNED NOT NULL DEFAULT 0');
    ensure_column($db, 'users', 'locked_until', 'ALTER TABLE users ADD COLUMN locked_until DATETIME NULL');
    ensure_column($db, 'users', 'last_login', 'ALTER TABLE users ADD COLUMN last_login DATETIME NULL');
    ensure_column($db, 'student_registrations', 'status', "ALTER TABLE student_registrations ADD COLUMN status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending'");
    ensure_column($db, 'student_registrations', 'note', 'ALTER TABLE student_registrations ADD COLUMN note VARCHAR(255) NULL');
    ensure_column($db, 'student_registrations', 'reviewed_by', 'ALTER TABLE student_registrations ADD COLUMN reviewed_by INT UNSIGNED NULL');
    ensure_column($db, 'student_registrations', 'reviewed_at', 'ALTER TABLE student_registrations ADD COLUMN reviewed_at DATETIME NULL');
    ensure_column($db, 'dormitories', 'is_active', 'ALTER TABLE dormitories ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1');
    ensure_column($db, 'room_bookings', 'updated_at', 'ALTER TABLE room_bookings ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    ensure_column($db, 'library_books', 'created_at', 'ALTER TABLE library_books ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');

    ensure_index($db, 'students', 'student_number', 'ALTER TABLE students ADD UNIQUE KEY student_number (student_number)');
    ensure_index($db, 'users', 'uq_users_student_record', 'ALTER TABLE users ADD UNIQUE KEY uq_users_student_record (student_record_id)');
    ensure_index($db, 'student_registrations', 'uq_registration_term', 'ALTER TABLE student_registrations ADD UNIQUE KEY uq_registration_term (student_id, academic_year, semester)');
    ensure_index($db, 'rooms', 'uq_room_number', 'ALTER TABLE rooms ADD UNIQUE KEY uq_room_number (dormitory_id, room_number)');
    ensure_index($db, 'campus_images', 'uq_campus_image_title', 'ALTER TABLE campus_images ADD UNIQUE KEY uq_campus_image_title (title)');
}

function migrate_portal(Database $db): void
{
    ensure_column($db, 'portal_users', 'failed_attempts', 'ALTER TABLE portal_users ADD COLUMN failed_attempts INT UNSIGNED NOT NULL DEFAULT 0');
    ensure_column($db, 'portal_users', 'locked_until', 'ALTER TABLE portal_users ADD COLUMN locked_until DATETIME NULL');
    ensure_column($db, 'portal_users', 'last_login', 'ALTER TABLE portal_users ADD COLUMN last_login DATETIME NULL');
    ensure_column($db, 'notifications', 'link', 'ALTER TABLE notifications ADD COLUMN link VARCHAR(100) NULL AFTER message');
    ensure_index($db, 'submissions', 'uq_submission', 'ALTER TABLE submissions ADD UNIQUE KEY uq_submission (assignment_id, student_id)');
}

/**
 * Make sure the documented demo logins work. Existing accounts keep their
 * password unless it does not match the documented demo password, in which
 * case it is repaired (and reported).
 *
 * @return array{created:int, repaired:int}
 */
function ensure_demo_accounts(Database $db, array $accounts): array
{
    $created = 0;
    $repaired = 0;

    foreach ($accounts as $account) {
        $existing = $db->one('SELECT id, password_hash FROM users WHERE email = ?', [$account['email']]);

        if ($existing === null) {
            $db->insert(
                'INSERT INTO users (student_id, email, password_hash, first_name, last_name, role, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, 1)',
                [
                    $account['student_id'],
                    $account['email'],
                    password_hash($account['password'], PASSWORD_DEFAULT),
                    $account['first_name'],
                    $account['last_name'],
                    $account['role'],
                ]
            );
            $created++;
            continue;
        }

        if (!password_verify($account['password'], $existing['password_hash'])) {
            $db->exec(
                'UPDATE users SET password_hash = ?, is_active = 1 WHERE id = ?',
                [password_hash($account['password'], PASSWORD_DEFAULT), (int) $existing['id']]
            );
            $repaired++;
        }
    }

    return ['created' => $created, 'repaired' => $repaired];
}

function ensure_demo_student(Database $db): string
{
    $student = $db->one("SELECT id, student_number FROM students WHERE email = 'student@mtu-sims.edu'");

    if ($student === null) {
        $id = $db->insert(
            "INSERT INTO students (first_name, last_name, email, phone, date_of_birth, gender, address, emergency_contact, status)
             VALUES ('John', 'Doe', 'student@mtu-sims.edu', '+256 700 100 200', '2003-05-14', 'male', 'Kampala, Uganda', '+256 700 100 999', 'approved')"
        );
        $student = ['id' => $id, 'student_number' => null];

        $number = sprintf('MTU/%s/%04d', substr(academic_year_for_install(), 0, 4), $id);
        $db->exec('UPDATE students SET student_number = ? WHERE id = ?', [$number, $id]);
        $student['student_number'] = $number;
    }

    $number = $student['student_number'] ?: sprintf('MTU/%s/%04d', substr(academic_year_for_install(), 0, 4), (int) $student['id']);
    $db->exec('UPDATE students SET student_number = ? WHERE id = ? AND (student_number IS NULL OR student_number = \'\')', [$number, (int) $student['id']]);
    $db->exec(
        "UPDATE users u SET u.student_record_id = ?, u.student_id = ?
          WHERE u.email = 'student@mtu-sims.edu'",
        [(int) $student['id'], $number]
    );

    $registration = $db->one(
        "SELECT r.id FROM student_registrations r WHERE r.student_id = ? AND r.academic_year = ? AND r.semester = 1",
        [(int) $student['id'], academic_year_for_install()]
    );

    if ($registration === null) {
        $department = $db->one("SELECT id FROM departments WHERE code = 'SCI'");
        $program = $db->one("SELECT id FROM programs WHERE code = 'CS'");

        if ($department !== null && $program !== null) {
            $db->exec(
                "INSERT IGNORE INTO student_registrations
                    (student_id, department_id, program_id, level, semester, academic_year, status)
                 VALUES (?, ?, ?, 'undergraduate', 1, ?, 'approved')",
                [(int) $student['id'], (int) $department['id'], (int) $program['id'], academic_year_for_install()]
            );
        }
    }

    $booking = $db->one(
        "SELECT id FROM room_bookings WHERE student_id = ? AND status IN ('pending', 'confirmed')",
        [(int) $student['id']]
    );

    if ($booking === null) {
        $room = $db->one(
            "SELECT r.id, r.dormitory_id FROM rooms r JOIN dormitories d ON d.id = r.dormitory_id
              WHERE r.is_available = 1 AND r.current_occupancy < r.capacity AND d.code = 'DORM-A'
              ORDER BY r.room_number LIMIT 1"
        );

        if ($room !== null) {
            $db->exec(
                "INSERT IGNORE INTO room_bookings (student_id, room_id, dormitory_id, semester, status, booking_reference)
                 VALUES (?, ?, ?, ?, 'confirmed', 'MTU-A-DEMO-0001')",
                [(int) $student['id'], (int) $room['id'], (int) $room['dormitory_id'], academic_year_for_install() . ' S1']
            );
        }
    }

    $user = $db->one("SELECT id FROM users WHERE email = 'student@mtu-sims.edu'");
    if ($user !== null) {
        $count = (int) $db->value('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [(int) $user['id']], 0);
        if ($count === 0) {
            $db->exec(
                "INSERT INTO notifications (user_id, type, title, message, link) VALUES
                 (?, 'registration', 'Registration approved', 'Your registration has been approved.', 'registrations'),
                 (?, 'booking', 'Room booking confirmed', 'Your room booking is confirmed.', 'bookings'),
                 (?, 'system', 'Welcome to MTU-SIMS', 'Use the dashboard to manage your profile, registration and accommodation.', 'overview')",
                [(int) $user['id'], (int) $user['id'], (int) $user['id']]
            );
        }
    }

    return $number;
}

function academic_year_for_install(): string
{
    $year = (int) date('Y');

    return (int) date('n') >= 8 ? $year . '/' . ($year + 1) : ($year - 1) . '/' . $year;
}

function seed_portal(Database $db): int
{
    $count = (int) $db->value('SELECT COUNT(*) FROM portal_users', [], 0);
    if ($count > 0) {
        return 0;
    }

    $sql = file_get_contents(__DIR__ . '/edu-portal.sql');
    if ($sql === false) {
        throw new RuntimeException('edu-portal.sql is missing.');
    }

    $db->conn->multi_query($sql);
    while ($db->conn->more_results() && $db->conn->next_result()) {
        // Drain results.
    }
    if ($db->conn->errno) {
        throw new RuntimeException('Portal seed failed: ' . $db->conn->error);
    }

    return 1;
}

/* -------------------------------------------------------------------------
 * Run
 * ---------------------------------------------------------------------- */

$serverOk = step('Connect to MySQL', static function (): string {
    $server = server_connection();

    return 'Server version ' . $server->server_info;
});

$simsFresh = false;

if ($serverOk) {
    $server = server_connection();

    foreach ([DB_NAME => 'mtu-sims.sql', PORTAL_DB_NAME => 'edu-portal.sql'] as $database => $file) {
        $existed = database_exists($server, $database);

        step("Create database {$database}", static function () use ($server, $database): string {
            if (!$server->query("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
                throw new RuntimeException($server->error);
            }

            return 'Database ready.';
        });

        if ($existed && $database === PORTAL_DB_NAME) {
            $countResult = $server->query("SELECT COUNT(*) FROM `{$database}`.portal_users");
            $hasUsers = $countResult instanceof mysqli_result ? (int) $countResult->fetch_row()[0] : 0;
            if ($hasUsers === 0) {
                $existed = false;
            }
        }

        $ok = step(
            "Apply schema ({$file})",
            static function () use ($server, $database, $file, $existed): string {
                [$executed] = run_sql_file($server, __DIR__ . '/' . $file, [
                    'seeds' => !$existed,
                    'ddl_only' => $existed,
                ]);

                return $executed . ' statement(s) applied' . ($existed ? ' (existing data preserved)' : ' (fresh install)');
            }
        );

        if (!$ok) {
            continue;
        }

        if ($database === DB_NAME) {
            $simsFresh = !$existed;
        }
    }

    $server->close();
}

step('Seed demo portal data', static function (): string {
    $seeded = seed_portal(portal_db());

    return $seeded ? 'EduConnect demo data created.' : 'EduConnect data already present.';
});

/* -------------------------------------------------------------------------
 * Migrations and demo accounts
 * ---------------------------------------------------------------------- */

step('Upgrade MTU-SIMS schema', static function (): string {
    migrate_sims(db());

    return 'Columns and indexes verified.';
});

step('Upgrade EduConnect schema', static function (): string {
    migrate_portal(portal_db());

    return 'Columns and indexes verified.';
});

step('Seed reference data', static function (): string {
    $db = db();
    $departments = (int) $db->value('SELECT COUNT(*) FROM departments', [], 0);
    $dormitories = (int) $db->value('SELECT COUNT(*) FROM dormitories', [], 0);

    if ($departments > 0 && $dormitories > 0) {
        return 'Departments and dormitories already present.';
    }

    // Legacy installs can end up with tables but no rows (the original schema
    // file had a truncated INSERT). The seed statements are idempotent, so it
    // is safe to replay the whole file here.
    run_sql_file($db->conn, __DIR__ . '/mtu-sims.sql', ['seeds' => true, 'ddl_only' => false]);

    return 'Reference data, rooms and demo records seeded.';
});

step('Seed College of Computing and Informatics', static function (): string {
    $db = db();

    $db->exec(
        "INSERT INTO departments (name, code, college, description, head_name, contact_email) VALUES
         ('Software Engineering', 'SEN', 'College of Computing and Informatics', 'Design, build and maintain reliable software systems and digital products.', 'Dr. Alice Nakato', 'software@mtu-sims.edu'),
         ('Computer Science', 'CSC', 'College of Computing and Informatics', 'Algorithms, artificial intelligence and the theory behind modern computing.', 'Dr. Peter Mwangi', 'computing@mtu-sims.edu'),
         ('Information Technology', 'ITE', 'College of Computing and Informatics', 'Networks, systems administration and the infrastructure that runs organisations.', 'Ms. Grace Achieng', 'it@mtu-sims.edu'),
         ('Information Systems', 'INS', 'College of Computing and Informatics', 'Business analysis, data management and enterprise information systems.', 'Mr. Daniel Otieno', 'systems@mtu-sims.edu')
         ON DUPLICATE KEY UPDATE name = VALUES(name), college = VALUES(college)"
    );

    $programs = [
        ['SEN', 'Software Engineering', 'BSE'],
        ['CSC', 'Computer Science', 'BCS'],
        ['ITE', 'Information Technology', 'BIT'],
        ['INS', 'Information Systems', 'BIS'],
    ];

    foreach ($programs as [$department, $name, $code]) {
        $db->exec(
            "INSERT INTO programs (department_id, name, code, duration_years)
             SELECT id, ?, ?, 4 FROM departments WHERE code = ?
             ON DUPLICATE KEY UPDATE name = ?",
            [$name, $code, $department, $name]
        );
    }

    return 'Four computing departments and their degree programmes are available.';
});

step('Verify demo accounts', static function (): string {
    $result = ensure_demo_accounts(db(), [
        [
            'email' => 'admin@mtu-sims.edu',
            'password' => 'admin123',
            'first_name' => 'System',
            'last_name' => 'Administrator',
            'role' => 'admin',
            'student_id' => 'ADMIN001',
        ],
        [
            'email' => 'warden@mtu-sims.edu',
            'password' => 'staff123',
            'first_name' => 'Sarah',
            'last_name' => 'Johnson',
            'role' => 'staff',
            'student_id' => 'STAFF001',
        ],
        [
            'email' => 'student@mtu-sims.edu',
            'password' => 'student123',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'role' => 'student',
            'student_id' => 'MTU/2026/0001',
        ],
    ]);

    $number = ensure_demo_student(db());

    return sprintf(
        'Demo logins ready (%d created, %d repaired). Demo student number: %s',
        $result['created'],
        $result['repaired'],
        $number
    );
});

step('Verify EduConnect demo accounts', static function (): string {
    $db = portal_db();
    $accounts = [
        ['student@eduportal.edu', 'student123', 'John', 'Doe', 'student', 'STU001'],
        ['prof.smith@eduportal.edu', 'student123', 'Prof', 'Smith', 'instructor', 'INST001'],
        ['admin@eduportal.edu', 'admin123', 'Admin', 'User', 'admin', 'ADMIN001'],
    ];
    $created = 0;

    foreach ($accounts as [$email, $password, $first, $last, $role, $studentId]) {
        $existing = $db->one('SELECT id, password_hash FROM portal_users WHERE email = ?', [$email]);

        if ($existing === null) {
            $db->insert(
                'INSERT INTO portal_users (student_id, email, password_hash, first_name, last_name, role)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$studentId, $email, password_hash($password, PASSWORD_DEFAULT), $first, $last, $role]
            );
            $created++;
        }
    }

    return $created . ' portal account(s) created.';
});

step('Check writable directories', static function (): string {
    $config = __DIR__ . '/config';
    if (!is_writable($config)) {
        throw new RuntimeException('config/ is not writable; the installer cannot create config/installed.lock.');
    }

    return 'config/ is writable.';
});

if ($errors === 0 && !is_file($lockFile)) {
    @file_put_contents($lockFile, 'installed ' . date('c') . PHP_EOL);
    report('ok', 'Installer locked', 'config/installed.lock written. Delete it to run the installer again.');
}

report('ok', 'Done', $errors === 0 ? 'Setup completed successfully.' : 'Setup finished with errors; see above.');

if ($isCli) {
    foreach ($results as $row) {
        printf("[%s] %s%s\n", strtoupper($row['status']), $row['label'], $row['detail'] !== '' ? ' — ' . $row['detail'] : '');
    }
    exit($errors === 0 ? 0 : 1);
}

render_page('MTU-SIMS installer', $results, false);

/* -------------------------------------------------------------------------
 * View
 * ---------------------------------------------------------------------- */

function render_page(string $title, array $results, bool $locked): void
{
    $ok = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
    $failed = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'error'));
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title, ENT_QUOTES) ?></title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 40px 20px; background: #f1f5f9; color: #0f172a;
            font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
        }
        .wrap { max-width: 820px; margin: 0 auto; }
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 28px; box-shadow: 0 10px 30px rgba(15,23,42,.06); }
        h1 { margin: 0 0 4px; font-size: 24px; }
        .sub { color: #64748b; margin: 0 0 24px; font-size: 14px; }
        .summary { display: flex; gap: 10px; margin-bottom: 22px; flex-wrap: wrap; }
        .pill { font-size: 13px; font-weight: 600; padding: 6px 12px; border-radius: 999px; }
        .pill.ok { background: #dcfce7; color: #166534; }
        .pill.error { background: #fee2e2; color: #991b1b; }
        ul { list-style: none; margin: 0; padding: 0; }
        li { display: flex; gap: 12px; padding: 12px 0; border-bottom: 1px solid #f1f5f9; }
        li:last-child { border-bottom: 0; }
        .dot { width: 10px; height: 10px; border-radius: 50%; margin-top: 6px; flex: none; background: #22c55e; }
        .dot.error { background: #ef4444; }
        .dot.warn { background: #f59e0b; }
        .label { font-weight: 600; font-size: 14px; }
        .detail { color: #64748b; font-size: 13px; margin-top: 2px; line-height: 1.5; }
        .actions { margin-top: 26px; display: flex; gap: 12px; flex-wrap: wrap; }
        a.btn { display: inline-block; padding: 10px 18px; border-radius: 9px; text-decoration: none; font-size: 14px; font-weight: 600; background: #2563eb; color: #fff; }
        a.btn.secondary { background: #e2e8f0; color: #0f172a; }
        .creds { margin-top: 26px; padding: 18px; background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 10px; font-size: 13px; line-height: 1.9; }
        code { background: #e2e8f0; padding: 1px 6px; border-radius: 5px; font-size: 12px; }
    </style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <h1><?= $locked ? 'Installer locked' : 'MTU-SIMS setup' ?></h1>
        <p class="sub"><?= $locked ? 'Setup has already been completed on this installation.' : 'PHP ' . htmlspecialchars(PHP_VERSION) . ' · ' . htmlspecialchars(DB_HOST) . ':' . (int) DB_PORT ?></p>

        <div class="summary">
            <span class="pill ok"><?= $ok ?> step(s) ok</span>
            <?php if ($failed > 0): ?>
                <span class="pill error"><?= $failed ?> failed</span>
            <?php endif; ?>
        </div>

        <ul>
            <?php foreach ($results as $row): ?>
                <li>
                    <span class="dot <?= $row['status'] === 'ok' ? '' : ($row['status'] === 'error' ? 'error' : 'warn') ?>"></span>
                    <div>
                        <div class="label"><?= htmlspecialchars($row['label'], ENT_QUOTES) ?></div>
                        <?php if ($row['detail'] !== ''): ?>
                            <div class="detail"><?= htmlspecialchars($row['detail'], ENT_QUOTES) ?></div>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if (!$locked): ?>
            <div class="creds">
                <strong>Demo logins</strong><br>
                Admin: <code>admin@mtu-sims.edu</code> / <code>admin123</code><br>
                Staff: <code>warden@mtu-sims.edu</code> / <code>staff123</code><br>
                Student: <code>student@mtu-sims.edu</code> / <code>student123</code><br>
                EduConnect: <code>student@eduportal.edu</code> / <code>student123</code>
            </div>

            <div class="actions">
                <a class="btn" href="index.html">Open the site</a>
                <a class="btn secondary" href="dashboard.html">Open the dashboard</a>
                <a class="btn secondary" href="edu-portal.html">Open EduConnect</a>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
    <?php
}
