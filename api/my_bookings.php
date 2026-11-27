<?php
declare(strict_types=1);

/**
 * GET  api/my_bookings.php — bookings for the signed-in student
 * POST api/my_bookings.php — { action: "cancel", booking_id: 12 }
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET', 'POST');

$user = require_auth([ROLE_STUDENT]);

if (empty($user['student_record_id'])) {
    ok([]);
}

$studentId = (int) $user['student_record_id'];

if (request_method() === 'GET') {
    $rows = db()->all(
        'SELECT b.id, b.semester, b.status, b.booking_reference, b.booking_date,
                r.room_number, r.room_type, r.capacity,
                d.name AS dormitory_name, d.code AS dormitory_code, d.semester_rate, d.year_rate
           FROM room_bookings b
           JOIN rooms r ON r.id = b.room_id
           JOIN dormitories d ON d.id = b.dormitory_id
          WHERE b.student_id = ?
          ORDER BY b.booking_date DESC',
        [$studentId]
    );

    ok($rows);
}

$data = validate(request_data(), [
    'action'     => 'required|in:cancel',
    'booking_id' => 'required|integer|min:1',
]);

$result = cancel_booking((int) $data['booking_id'], $studentId, false);

ok($result, 'Booking ' . $result['reference'] . ' cancelled.');
