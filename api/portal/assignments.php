<?php
declare(strict_types=1);

/**
 * GET   api/portal/assignments.php — assignments for the caller with submission state
 * POST  api/portal/assignments.php — instructors/admins create an assignment
 * PATCH api/portal/assignments.php — instructors/admins edit an assignment
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];
$isStaff = in_array($user['role'], ['instructor', 'admin'], true);

if (request_method() === 'GET') {
    $courseFilter = (int) query('course_id', 0);
    $status = (string) query('status', 'all');
    $limit = min(200, max(1, (int) query('limit', 100)));

    $courseIds = portal_course_ids($user);

    if ($courseFilter > 0) {
        portal_require_course($user, $courseFilter);
        $courseIds = [$courseFilter];
    }

    if ($courseIds === []) {
        ok([]);
    }

    $in = implode(',', array_map('intval', $courseIds));

    $where = ["a.course_id IN ({$in})"];

    switch ($status) {
        case 'upcoming':
            $where[] = '(a.due_date IS NULL OR a.due_date >= NOW())';
            $where[] = 's.id IS NULL';
            break;
        case 'submitted':
            $where[] = "s.status IN ('submitted', 'late')";
            break;
        case 'graded':
            $where[] = "s.status = 'graded'";
            break;
        case 'overdue':
            $where[] = 'a.due_date < NOW()';
            $where[] = 's.id IS NULL';
            break;
    }

    $clause = implode(' AND ', $where);

    $rows = $db->all(
        "SELECT a.id, a.course_id, a.title, a.description, a.type, a.total_points, a.due_date, a.created_at,
                c.course_code, c.course_name, c.color_theme,
                s.id AS submission_id, s.status AS submission_status, s.score, s.submitted_at, s.feedback,
                (SELECT COUNT(*) FROM submissions x WHERE x.assignment_id = a.id) AS submission_count,
                CASE WHEN a.due_date IS NULL THEN NULL
                     ELSE TIMESTAMPDIFF(HOUR, NOW(), a.due_date) END AS hours_left
           FROM assignments a
           JOIN courses c ON c.id = a.course_id
           LEFT JOIN submissions s ON s.assignment_id = a.id AND s.student_id = ?
          WHERE {$clause}
          ORDER BY (a.due_date IS NULL), a.due_date ASC
          LIMIT {$limit}",
        [$userId]
    );

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['course_id'] = (int) $row['course_id'];
        $row['total_points'] = (int) $row['total_points'];
        $row['score'] = $row['score'] !== null ? (float) $row['score'] : null;
        $row['submitted'] = $row['submission_id'] !== null;
        $row['overdue'] = $row['due_date'] !== null
            && strtotime((string) $row['due_date']) < time()
            && !$row['submitted'];
        $row['hours_left'] = $row['hours_left'] !== null ? (int) $row['hours_left'] : null;
    }
    unset($row);

    ok($rows);
}

if (!$isStaff) {
    fail('Only instructors can manage assignments.', 403);
}

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'course_id'    => 'required|integer|min:1',
        'title'        => 'required|string|max:200',
        'description'  => 'nullable|string|max:5000',
        'type'         => 'nullable|in:homework,quiz,project,exam,essay',
        'total_points' => 'nullable|integer|min:1|max:1000',
        'due_date'     => 'nullable|string|max:30',
    ]);

    $course = portal_require_course($user, (int) $data['course_id']);

    $id = $db->insert(
        'INSERT INTO assignments (course_id, title, description, type, total_points, due_date)
         VALUES (?, ?, ?, ?, ?, ?)',
        [
            (int) $course['id'],
            $data['title'],
            $data['description'],
            $data['type'] ?? 'homework',
            $data['total_points'] ?? 100,
            portal_datetime($data['due_date']),
        ]
    );

    // Let every actively enrolled student know.
    $students = $db->all(
        "SELECT student_id FROM enrollments WHERE course_id = ? AND status = 'active'",
        [(int) $course['id']]
    );

    foreach ($students as $student) {
        portal_notify(
            (int) $student['student_id'],
            'assignment',
            'New assignment in ' . $course['course_code'],
            $data['title'],
            'assignments'
        );
    }

    ok(['id' => $id], 'Assignment created.', 201);
}

/* PATCH */

$data = validate(request_data(), [
    'id'           => 'required|integer|min:1',
    'title'        => 'nullable|string|max:200',
    'description'  => 'nullable|string|max:5000',
    'type'         => 'nullable|in:homework,quiz,project,exam,essay',
    'total_points' => 'nullable|integer|min:1|max:1000',
    'due_date'     => 'nullable|string|max:30',
]);

$assignment = $db->one('SELECT * FROM assignments WHERE id = ?', [(int) $data['id']]);

if ($assignment === null) {
    fail('Assignment not found.', 404);
}

portal_require_course($user, (int) $assignment['course_id']);

$fields = [];
$params = [];

foreach (['title', 'description', 'type', 'total_points'] as $field) {
    if ($data[$field] !== null) {
        $fields[] = "{$field} = ?";
        $params[] = $data[$field];
    }
}

if ($data['due_date'] !== null) {
    $fields[] = 'due_date = ?';
    $params[] = portal_datetime($data['due_date']);
}

if ($fields === []) {
    fail('Nothing to update.', 422);
}

$params[] = (int) $assignment['id'];
$db->exec('UPDATE assignments SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

ok(['id' => (int) $assignment['id']], 'Assignment updated.');
