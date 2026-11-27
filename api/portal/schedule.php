<?php
declare(strict_types=1);

/**
 * GET    api/portal/schedule.php — timetable and deadlines in a date window
 * POST   api/portal/schedule.php — instructors/admins add an event
 * DELETE api/portal/schedule.php — instructors/admins remove an event
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'DELETE');

$user = require_portal_auth();
$db = portal_db();
$isStaff = in_array($user['role'], ['instructor', 'admin'], true);

if (request_method() === 'GET') {
    $from = (string) query('from', date('Y-m-d'));
    $to = (string) query('to', date('Y-m-d', strtotime($from . ' +13 days')));

    if (strtotime($from) === false || strtotime($to) === false) {
        fail('Dates must be valid YYYY-MM-DD values.', 422);
    }

    $courseIds = portal_course_ids($user);

    $where = ['DATE(e.start_time) BETWEEN ? AND ?'];
    $params = [date('Y-m-d', strtotime($from)), date('Y-m-d', strtotime($to))];

    if ($courseIds !== []) {
        $where[] = '(e.course_id IS NULL OR e.course_id IN (' . implode(',', array_map('intval', $courseIds)) . '))';
    } else {
        $where[] = 'e.course_id IS NULL';
    }

    $rows = $db->all(
        'SELECT e.id, e.course_id, e.title, e.description, e.event_type, e.start_time, e.end_time,
                e.room, e.is_recurring,
                c.course_code, c.course_name, c.color_theme
           FROM schedule_events e
           LEFT JOIN courses c ON c.id = e.course_id
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY e.start_time
          LIMIT 500',
        $params
    );

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['course_id'] = $row['course_id'] !== null ? (int) $row['course_id'] : null;
    }
    unset($row);

    ok(['from' => $from, 'to' => $to, 'events' => $rows]);
}

if (!$isStaff) {
    fail('Only instructors can manage the timetable.', 403);
}

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'course_id'  => 'nullable|integer|min:1',
        'title'      => 'required|string|max:200',
        'description' => 'nullable|string|max:2000',
        'event_type' => 'nullable|in:lecture,lab,exam,quiz,deadline,study_group',
        'start_time' => 'required|string|max:30',
        'end_time'   => 'nullable|string|max:30',
        'room'       => 'nullable|string|max:50',
    ]);

    $start = portal_datetime($data['start_time']);
    $end = portal_datetime($data['end_time']);

    if ($start === null) {
        fail('Enter a valid start date and time.', 422);
    }

    if ($data['course_id'] !== null) {
        portal_require_course($user, (int) $data['course_id']);
    }

    $id = $db->insert(
        'INSERT INTO schedule_events (course_id, title, description, event_type, start_time, end_time, room)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [
            $data['course_id'] !== null ? (int) $data['course_id'] : null,
            $data['title'],
            $data['description'],
            $data['event_type'] ?? 'lecture',
            $start,
            $end,
            $data['room'],
        ]
    );

    ok(['id' => $id], 'Event added to the timetable.', 201);
}

/* DELETE */

$data = validate(request_data(), [
    'id' => 'required|integer|min:1',
]);

$event = $db->one('SELECT * FROM schedule_events WHERE id = ?', [(int) $data['id']]);

if ($event === null) {
    fail('Event not found.', 404);
}

if ($event['course_id'] !== null) {
    portal_require_course($user, (int) $event['course_id']);
}

$db->exec('DELETE FROM schedule_events WHERE id = ?', [(int) $event['id']]);

ok(['id' => (int) $event['id']], 'Event removed.');
