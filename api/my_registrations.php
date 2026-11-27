<?php
declare(strict_types=1);

/**
 * GET api/my_registrations.php — registrations belonging to the signed-in student.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET');

$user = require_auth([ROLE_STUDENT]);

if (empty($user['student_record_id'])) {
    ok([]);
}

$rows = db()->all(
    'SELECT r.id, r.level, r.semester, r.academic_year, r.status, r.note, r.registration_date, r.reviewed_at,
            d.name AS department_name, d.code AS department_code,
            p.name AS program_name, p.code AS program_code, p.duration_years
       FROM student_registrations r
       JOIN departments d ON d.id = r.department_id
       JOIN programs p ON p.id = r.program_id
      WHERE r.student_id = ?
      ORDER BY r.registration_date DESC',
    [(int) $user['student_record_id']]
);

ok($rows);
