<?php
declare(strict_types=1);

/**
 * GET   api/portal/submissions.php — own submissions, or a class roster for staff
 * POST  api/portal/submissions.php — student submits (or re-submits) work
 * PATCH api/portal/submissions.php — instructor records a score and feedback
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];
$isStaff = in_array($user['role'], ['instructor', 'admin'], true);

if (request_method() === 'GET') {
    $assignmentId = (int) query('assignment_id', 0);

    if ($isStaff) {
        if ($assignmentId === 0) {
            fail('Provide an assignment_id to view the marker sheet.', 422);
        }

        $assignment = $db->one(
            'SELECT a.*, c.course_code FROM assignments a JOIN courses c ON c.id = a.course_id WHERE a.id = ?',
            [$assignmentId]
        );

        if ($assignment === null) {
            fail('Assignment not found.', 404);
        }

        portal_require_course($user, (int) $assignment['course_id']);

        $rows = $db->all(
            "SELECT e.student_id, pu.student_id AS student_number,
                    CONCAT(pu.first_name, ' ', pu.last_name) AS student_name,
                    s.id AS submission_id, s.submission_text, s.file_url, s.submitted_at,
                    s.score, s.feedback, s.status
               FROM enrollments e
               JOIN portal_users pu ON pu.id = e.student_id
               LEFT JOIN submissions s ON s.assignment_id = ? AND s.student_id = e.student_id
              WHERE e.course_id = ? AND e.status = 'active'
              ORDER BY pu.last_name, pu.first_name",
            [$assignmentId, (int) $assignment['course_id']]
        );

        ok(['assignment' => $assignment, 'rows' => $rows]);
    }

    $sql = "SELECT s.id, s.assignment_id, s.submission_text, s.file_url, s.submitted_at,
                   s.score, s.feedback, s.status,
                   a.title AS assignment_title, a.total_points, a.due_date,
                   c.course_code, c.course_name
              FROM submissions s
              JOIN assignments a ON a.id = s.assignment_id
              JOIN courses c ON c.id = a.course_id
             WHERE s.student_id = ?";
    $params = [$userId];

    if ($assignmentId > 0) {
        $sql .= ' AND s.assignment_id = ?';
        $params[] = $assignmentId;
    }

    $sql .= ' ORDER BY s.submitted_at DESC';

    ok($db->all($sql, $params));
}

if (request_method() === 'POST') {
    if ($user['role'] !== 'student') {
        fail('Only students can submit coursework.', 403);
    }

    $data = validate(request_data(), [
        'assignment_id'   => 'required|integer|min:1',
        'submission_text' => 'nullable|string|max:20000',
        'file_url'        => 'nullable|string|max:255',
    ]);

    if (($data['submission_text'] === null || $data['submission_text'] === '') && ($data['file_url'] === null || $data['file_url'] === '')) {
        fail('Attach a file or write your submission before sending.', 422);
    }

    $assignment = $db->one(
        'SELECT a.id, a.title, a.course_id, a.due_date, c.course_code FROM assignments a JOIN courses c ON c.id = a.course_id WHERE a.id = ?',
        [(int) $data['assignment_id']]
    );

    if ($assignment === null) {
        fail('Assignment not found.', 404);
    }

    portal_require_course($user, (int) $assignment['course_id']);

    $enrolled = $db->one(
        "SELECT id FROM enrollments WHERE student_id = ? AND course_id = ? AND status <> 'dropped'",
        [$userId, (int) $assignment['course_id']]
    );

    if ($enrolled === null) {
        fail('You are not enrolled in that course.', 403);
    }

    $late = $assignment['due_date'] !== null && strtotime((string) $assignment['due_date']) < time();
    $status = $late ? 'late' : 'submitted';

    $existing = $db->one(
        'SELECT id FROM submissions WHERE assignment_id = ? AND student_id = ?',
        [(int) $assignment['id'], $userId]
    );

    if ($existing !== null) {
        $db->exec(
            'UPDATE submissions
                SET submission_text = ?, file_url = ?, submitted_at = NOW(), status = ?
              WHERE id = ?',
            [$data['submission_text'], $data['file_url'], $status, (int) $existing['id']]
        );

        $submissionId = (int) $existing['id'];
        $message = $late ? 'Re-submitted (marked late).' : 'Submission updated.';
    } else {
        $submissionId = $db->insert(
            'INSERT INTO submissions (assignment_id, student_id, submission_text, file_url, status)
             VALUES (?, ?, ?, ?, ?)',
            [(int) $assignment['id'], $userId, $data['submission_text'], $data['file_url'], $status]
        );

        $message = $late ? 'Submitted (marked late).' : 'Submitted. Good luck!';

        portal_notify(
            $userId,
            'submission',
            'Submission received',
            $assignment['course_code'] . ': ' . $assignment['title'],
            'assignments'
        );
    }

    ok(['submission_id' => $submissionId, 'status' => $status], $message, $existing === null ? 201 : 200);
}

/* PATCH — grading */

if (!$isStaff) {
    fail('Only instructors can grade submissions.', 403);
}

$data = validate(request_data(), [
    'submission_id' => 'required|integer|min:1',
    'score'         => 'nullable|numeric|min:0|max:1000',
    'feedback'      => 'nullable|string|max:5000',
]);

$submission = $db->one(
    'SELECT s.*, a.course_id, a.title, a.total_points, a.id AS assignment_id, c.course_code
       FROM submissions s
       JOIN assignments a ON a.id = s.assignment_id
       JOIN courses c ON c.id = a.course_id
      WHERE s.id = ?',
    [(int) $data['submission_id']]
);

if ($submission === null) {
    fail('Submission not found.', 404);
}

portal_require_course($user, (int) $submission['course_id']);

if ($data['score'] !== null && (float) $data['score'] > (float) $submission['total_points']) {
    fail('The score cannot exceed ' . $submission['total_points'] . ' points.', 422);
}

$db->exec(
    'UPDATE submissions SET score = ?, feedback = ?, status = ? WHERE id = ?',
    [$data['score'], $data['feedback'], $data['score'] !== null ? 'graded' : $submission['status'], (int) $submission['id']]
);

// Mirror the score into the student's course average so the dashboard and
// transcript stay in sync with marked work.
if ($data['score'] !== null) {
    $average = $db->value(
        'SELECT AVG(s.score)
           FROM submissions s
           JOIN assignments a ON a.id = s.assignment_id
          WHERE s.student_id = ? AND s.score IS NOT NULL AND a.course_id = ?',
        [(int) $submission['student_id'], (int) $submission['course_id']]
    );

    if ($average !== null) {
        $db->exec(
            'UPDATE enrollments SET current_grade = ? WHERE student_id = ? AND course_id = ?',
            [round((float) $average, 2), (int) $submission['student_id'], (int) $submission['course_id']]
        );
    }
}

portal_notify(
    (int) $submission['student_id'],
    'grade',
    'Marked: ' . $submission['course_code'],
    $submission['title'] . ($data['score'] !== null ? ' scored ' . $data['score'] . '/' . $submission['total_points'] : ' was updated') . '.',
    'grades'
);

ok(['submission_id' => (int) $submission['id']], 'Submission updated.');
