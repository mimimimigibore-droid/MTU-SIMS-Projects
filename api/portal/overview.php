<?php
declare(strict_types=1);

/**
 * GET api/portal/overview.php — everything the EduConnect dashboard needs in a
 * single round trip: stats, current courses, upcoming work and today's classes.
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];
$isStudent = $user['role'] === 'student';

$courseIds = portal_course_ids($user);
$in = $courseIds === [] ? 'NULL' : implode(',', array_map('intval', $courseIds));

/* ---- Stats ------------------------------------------------------------- */

$stats = [
    'courses'            => count($courseIds),
    'credits'            => 0,
    'pending_assignments' => 0,
    'average_grade'      => null,
    'gpa'                => null,
    'unread_notifications' => 0,
    'unread_messages'    => 0,
];

if ($courseIds !== []) {
    $stats['credits'] = (int) $db->value(
        "SELECT COALESCE(SUM(credits), 0) FROM courses WHERE id IN ({$in})",
        [],
        0
    );

    $stats['pending_assignments'] = (int) $db->value(
        "SELECT COUNT(*)
           FROM assignments a
          WHERE a.course_id IN ({$in})
            AND (a.due_date IS NULL OR a.due_date >= NOW())
            AND NOT EXISTS (
                SELECT 1 FROM submissions s
                 WHERE s.assignment_id = a.id AND s.student_id = ?)",
        [$userId],
        0
    );
}

if ($isStudent) {
    $average = $db->value(
        'SELECT AVG(current_grade) FROM enrollments WHERE student_id = ? AND current_grade IS NOT NULL',
        [$userId]
    );
    $stats['average_grade'] = $average !== null ? round((float) $average, 1) : null;
    $stats['gpa'] = portal_gpa($userId)['gpa'];
}

$stats['unread_notifications'] = (int) $db->value(
    'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
    [$userId],
    0
);

$stats['unread_messages'] = (int) $db->value(
    'SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0',
    [$userId],
    0
);

/* ---- Current courses --------------------------------------------------- */

$courses = [];

if ($courseIds !== []) {
    $courses = $db->all(
        "SELECT c.id, c.course_code, c.course_name, c.color_theme, c.schedule_days, c.schedule_time,
                c.room, c.credits,
                CONCAT(u.first_name, ' ', u.last_name) AS instructor_name,
                e.progress_percent, e.current_grade, e.status AS enrollment_status
           FROM courses c
           LEFT JOIN portal_users u ON u.id = c.instructor_id
           LEFT JOIN enrollments e ON e.course_id = c.id AND e.student_id = ?
          WHERE c.id IN ({$in})
          ORDER BY c.course_code
          LIMIT 6",
        [$userId]
    );
}

/* ---- Upcoming assignments --------------------------------------------- */

$upcoming = [];

if ($courseIds !== []) {
    $upcoming = $db->all(
        "SELECT a.id, a.title, a.type, a.due_date, a.total_points,
                c.course_code, c.course_name,
                s.id AS submission_id, s.status AS submission_status, s.score
           FROM assignments a
           JOIN courses c ON c.id = a.course_id
           LEFT JOIN submissions s ON s.assignment_id = a.id AND s.student_id = ?
          WHERE a.course_id IN ({$in})
            AND (a.due_date IS NULL OR a.due_date >= NOW())
          ORDER BY (a.due_date IS NULL), a.due_date ASC
          LIMIT 6",
        [$userId]
    );
}

/* ---- Today's schedule -------------------------------------------------- */

$today = [];

if ($courseIds !== []) {
    $today = $db->all(
        "SELECT e.id, e.title, e.event_type, e.start_time, e.end_time, e.room,
                c.course_code
           FROM schedule_events e
           LEFT JOIN courses c ON c.id = e.course_id
          WHERE (e.course_id IS NULL OR e.course_id IN ({$in}))
            AND DATE(e.start_time) = CURDATE()
          ORDER BY e.start_time",
        []
    );
}

/* ---- Notifications ----------------------------------------------------- */

$notifications = $db->all(
    'SELECT id, type, title, message, link, is_read, created_at
       FROM notifications
      WHERE user_id = ?
      ORDER BY created_at DESC
      LIMIT 5',
    [$userId]
);

/* ---- Study groups ------------------------------------------------------ */

$groups = $db->all(
    'SELECT g.id, g.name, g.meeting_time, g.location,
            (SELECT COUNT(*) FROM study_group_members m WHERE m.group_id = g.id) AS member_count
       FROM study_groups g
       JOIN study_group_members me ON me.group_id = g.id AND me.user_id = ?
      ORDER BY g.meeting_time IS NULL, g.meeting_time
      LIMIT 4',
    [$userId]
);

ok([
    'user'          => portal_user_payload($user, csrf_token()),
    'stats'         => $stats,
    'courses'       => $courses,
    'upcoming'      => $upcoming,
    'today'         => $today,
    'notifications' => $notifications,
    'groups'        => $groups,
]);
