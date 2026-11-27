<?php
declare(strict_types=1);

/**
 * GET api/portal/grades.php — transcript and GPA for students, class summary
 * for instructors and admins.
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if ($user['role'] === 'student') {
    $rows = $db->all(
        'SELECT e.id AS enrollment_id, e.progress_percent, e.current_grade, e.status, e.enrollment_date,
                c.id AS course_id, c.course_code, c.course_name, c.credits, c.color_theme, c.semester, c.year,
                CONCAT(u.first_name, " ", u.last_name) AS instructor_name
           FROM enrollments e
           JOIN courses c ON c.id = e.course_id
           LEFT JOIN portal_users u ON u.id = c.instructor_id
          WHERE e.student_id = ?
          ORDER BY c.year DESC, c.semester, c.course_code',
        [$userId]
    );

    $totalCredits = 0;
    $earnedCredits = 0;

    foreach ($rows as &$row) {
        $row['credits'] = (int) $row['credits'];
        $row['progress_percent'] = (int) $row['progress_percent'];
        $row['current_grade'] = $row['current_grade'] !== null ? round((float) $row['current_grade'], 2) : null;
        $row['letter'] = $row['current_grade'] !== null ? portal_letter_grade($row['current_grade']) : null;
        $row['points'] = $row['current_grade'] !== null ? portal_grade_point($row['current_grade']) : null;

        $totalCredits += $row['credits'];

        if ($row['status'] === 'completed' && $row['current_grade'] !== null && $row['current_grade'] >= 50) {
            $earnedCredits += $row['credits'];
        }
    }
    unset($row);

    $gpa = portal_gpa($userId);

    ok([
        'transcript'    => $rows,
        'gpa'           => $gpa['gpa'],
        'graded_courses' => $gpa['graded'],
        'credits'       => [
            'registered' => $totalCredits,
            'earned'     => $earnedCredits,
        ],
        'scale'         => [
            ['min' => 80, 'letter' => 'A',  'points' => 4.0],
            ['min' => 75, 'letter' => 'B+', 'points' => 3.5],
            ['min' => 70, 'letter' => 'B',  'points' => 3.0],
            ['min' => 65, 'letter' => 'C+', 'points' => 2.5],
            ['min' => 60, 'letter' => 'C',  'points' => 2.0],
            ['min' => 55, 'letter' => 'D+', 'points' => 1.5],
            ['min' => 50, 'letter' => 'D',  'points' => 1.0],
        ],
    ]);
}

$courseIds = portal_course_ids($user);

if ($courseIds === []) {
    ok(['courses' => [], 'summary' => ['average' => null, 'graded' => 0, 'students' => 0]]);
}

$in = implode(',', array_map('intval', $courseIds));

$courses = $db->all(
    "SELECT c.id, c.course_code, c.course_name, c.credits,
            COUNT(e.id) AS student_count,
            ROUND(AVG(e.current_grade), 2) AS average_grade,
            SUM(CASE WHEN e.current_grade >= 50 THEN 1 ELSE 0 END) AS passing,
            SUM(CASE WHEN e.current_grade IS NOT NULL AND e.current_grade < 50 THEN 1 ELSE 0 END) AS failing,
            SUM(CASE WHEN e.current_grade IS NOT NULL THEN 1 ELSE 0 END) AS graded
       FROM courses c
       LEFT JOIN enrollments e ON e.course_id = c.id AND e.status = 'active'
      WHERE c.id IN ({$in})
      GROUP BY c.id
      ORDER BY c.course_code",
    []
);

$summary = $db->one(
    "SELECT ROUND(AVG(e.current_grade), 2) AS average, COUNT(e.current_grade) AS graded, COUNT(e.id) AS students
       FROM enrollments e
      WHERE e.course_id IN ({$in})",
    []
);

ok([
    'courses' => $courses,
    'summary' => [
        'average'  => $summary['average'] !== null ? (float) $summary['average'] : null,
        'graded'   => (int) ($summary['graded'] ?? 0),
        'students' => (int) ($summary['students'] ?? 0),
    ],
]);
