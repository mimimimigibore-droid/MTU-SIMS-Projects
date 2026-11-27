<?php
declare(strict_types=1);

/**
 * GET   api/portal/courses.php — catalogue with the caller's progress
 * POST  api/portal/courses.php — enrol the signed-in student in a course
 * PATCH api/portal/courses.php — staff update an enrolment (progress/grade)
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $search = trim((string) query('q', ''));
    $catalogue = query('catalogue') === '1';

    // Students browsing the catalogue see every active course plus an
    // `enrolled` flag so the UI can offer "enrol" or "continue".
    if ($user['role'] === 'student' && $catalogue) {
        $rows = $db->all(
            'SELECT c.*, CONCAT(u.first_name, " ", u.last_name) AS instructor_name,
                    e.id AS enrollment_id, e.progress_percent, e.current_grade, e.status AS enrollment_status,
                    (SELECT COUNT(*) FROM enrollments x WHERE x.course_id = c.id AND x.status = "active") AS enrolled_count
               FROM courses c
               LEFT JOIN portal_users u ON u.id = c.instructor_id
               LEFT JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?
              WHERE c.is_active = 1
              ORDER BY c.course_code',
            [$userId]
        );
    } else {
        $courseIds = portal_course_ids($user);
        $rows = [];

        if ($courseIds !== []) {
            $in = implode(',', array_map('intval', $courseIds));
            $rows = $db->all(
                "SELECT c.*, CONCAT(u.first_name, ' ', u.last_name) AS instructor_name,
                        e.id AS enrollment_id, e.progress_percent, e.current_grade, e.status AS enrollment_status,
                        (SELECT COUNT(*) FROM enrollments x WHERE x.course_id = c.id AND x.status = 'active') AS enrolled_count,
                        (SELECT COUNT(*) FROM assignments a WHERE a.course_id = c.id) AS assignment_count,
                        (SELECT COUNT(*) FROM assignments a WHERE a.course_id = c.id AND a.due_date >= NOW()) AS open_assignment_count
                   FROM courses c
                   LEFT JOIN portal_users u ON u.id = c.instructor_id
                   LEFT JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?
                  WHERE c.id IN ({$in})
                  ORDER BY c.course_code",
                [$userId]
            );
        }
    }

    if ($search !== '') {
        $needle = mb_strtolower($search);
        $rows = array_values(array_filter($rows, static function (array $row) use ($needle): bool {
            return str_contains(mb_strtolower($row['course_code'] . ' ' . $row['course_name']), $needle);
        }));
    }

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['credits'] = (int) $row['credits'];
        $row['enrolled'] = $row['enrollment_id'] !== null;
        $row['progress_percent'] = $row['progress_percent'] !== null ? (int) $row['progress_percent'] : 0;
        $row['current_grade'] = $row['current_grade'] !== null ? (float) $row['current_grade'] : null;
    }
    unset($row);

    ok($rows);
}

if (request_method() === 'POST') {
    if ($user['role'] !== 'student') {
        fail('Only students can enrol themselves in a course.', 403);
    }

    $data = validate(request_data(), [
        'course_id' => 'required|integer|min:1',
    ]);

    $courseId = (int) $data['course_id'];
    $course = $db->one('SELECT id, course_name, is_active FROM courses WHERE id = ?', [$courseId]);

    if ($course === null || !(int) $course['is_active']) {
        fail('That course is not open for enrolment.', 404);
    }

    $existing = $db->one(
        'SELECT id, status FROM enrollments WHERE student_id = ? AND course_id = ?',
        [$userId, $courseId]
    );

    if ($existing !== null) {
        if ($existing['status'] === 'dropped') {
            $db->exec("UPDATE enrollments SET status = 'active' WHERE id = ?", [(int) $existing['id']]);
            ok(['enrollment_id' => (int) $existing['id'], 'course_id' => $courseId], 'Enrolment restored.');
        }

        fail('You are already enrolled in ' . $course['course_name'] . '.', 409);
    }

    $enrollmentId = $db->insert(
        'INSERT INTO enrollments (student_id, course_id) VALUES (?, ?)',
        [$userId, $courseId]
    );

    portal_notify(
        $userId,
        'enrollment',
        'Enrolled in ' . $course['course_name'],
        'You are now enrolled in ' . $course['course_name'] . '. Open the course to view its assignments.',
        'courses'
    );

    ok(['enrollment_id' => $enrollmentId, 'course_id' => $courseId], 'Enrolled in ' . $course['course_name'] . '.', 201);
}

/* PATCH — instructors and admins record progress or a final grade. */

$data = validate(request_data(), [
    'enrollment_id'    => 'required|integer|min:1',
    'progress_percent' => 'nullable|integer|min:0|max:100',
    'current_grade'    => 'nullable|numeric|min:0|max:100',
    'status'           => 'nullable|in:active,completed,dropped',
]);

$enrollment = $db->one(
    'SELECT e.*, c.course_name, c.course_code FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.id = ?',
    [(int) $data['enrollment_id']]
);

if ($enrollment === null) {
    fail('Enrolment not found.', 404);
}

portal_require_course($user, (int) $enrollment['course_id']);

if ($user['role'] === 'student') {
    fail('Students cannot change their own grades.', 403);
}

$fields = [];
$params = [];

foreach (['progress_percent', 'current_grade', 'status'] as $field) {
    if ($data[$field] !== null) {
        $fields[] = "{$field} = ?";
        $params[] = $data[$field];
    }
}

if ($fields === []) {
    fail('Nothing to update.', 422);
}

$params[] = (int) $enrollment['id'];
$db->exec('UPDATE enrollments SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

portal_notify(
    (int) $enrollment['student_id'],
    'grade',
    'Update for ' . $enrollment['course_code'],
    $data['current_grade'] !== null
        ? 'Your current grade is now ' . $data['current_grade'] . '%.'
        : 'Your course progress has been updated.',
    'grades'
);

ok(['enrollment_id' => (int) $enrollment['id']], 'Enrolment updated.');
