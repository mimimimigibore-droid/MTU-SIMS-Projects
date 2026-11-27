<?php
declare(strict_types=1);

/**
 * POST api/booking.php
 * Body: { dormitory: "DORM-A" | 1, semester?: "2026/2027 S1" }
 *
 * Books the first free bed in a dormitory for the signed-in student.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('POST');

$user = require_auth([ROLE_STUDENT]);

if (empty($user['student_record_id'])) {
    fail('Only student accounts can book a room.', 403);
}

$payload = normalize_keys(request_data(), ['dormId' => 'dormitory']);

$data = validate($payload, [
    'dormitory' => 'required|string|max:20',
    'semester'  => 'nullable|string|max:20',
]);

$booking = db()->transaction(static function (Database $db) use ($user, $data): array {
    return book_room(
        (int) $user['student_record_id'],
        (string) $data['dormitory'],
        $data['semester'] ?? null,
        $db
    );
});

audit_log('booking.create', 'room_bookings', (int) $booking['booking_id'], ['reference' => $booking['reference']]);

ok($booking, 'Room ' . $booking['room_number'] . ' booked. Reference ' . $booking['reference'] . '.', 201);
