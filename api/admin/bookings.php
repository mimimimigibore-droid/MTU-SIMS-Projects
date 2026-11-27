<?php
declare(strict_types=1);

/**
 * GET   api/admin/bookings.php — paginated bookings
 * PATCH api/admin/bookings.php — { id, status }  status: pending|confirmed|cancelled
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');
require_staff();

$db = db();

if (request_method() === 'GET') {
    [$page, $perPage, $offset] = pagination(20);

    $search = trim((string) query('q', ''));
    $status = trim((string) query('status', ''));
    $dormitoryId = query('dormitory_id');

    $where = ['1 = 1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_number LIKE ? OR b.booking_reference LIKE ? OR r.room_number LIKE ?)';
        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term, $term, $term);
    }

    if (in_array($status, ['pending', 'confirmed', 'cancelled'], true)) {
        $where[] = 'b.status = ?';
        $params[] = $status;
    }

    if ($dormitoryId !== null && $dormitoryId !== '') {
        $where[] = 'b.dormitory_id = ?';
        $params[] = (int) $dormitoryId;
    }

    $clause = implode(' AND ', $where);

    $total = (int) $db->value(
        "SELECT COUNT(*) FROM room_bookings b
           JOIN students s ON s.id = b.student_id
           JOIN rooms r ON r.id = b.room_id
          WHERE {$clause}",
        $params,
        0
    );

    $rows = $db->all(
        "SELECT b.id, b.semester, b.status, b.booking_reference, b.booking_date,
                s.id AS student_id, s.student_number, s.first_name, s.last_name, s.email, s.phone,
                r.id AS room_id, r.room_number, r.room_type,
                d.id AS dormitory_id, d.name AS dormitory_name, d.code AS dormitory_code
           FROM room_bookings b
           JOIN students s ON s.id = b.student_id
           JOIN rooms r ON r.id = b.room_id
           JOIN dormitories d ON d.id = b.dormitory_id
          WHERE {$clause}
          ORDER BY FIELD(b.status, 'pending', 'confirmed', 'cancelled'), b.booking_date DESC
          LIMIT {$perPage} OFFSET {$offset}",
        $params
    );

    json_response([
        'success' => true,
        'data'    => $rows,
        'total'   => $total,
        'page'    => $page,
        'per_page' => $perPage,
    ]);
}

$data = validate(request_data(), [
    'id'     => 'required|integer|min:1',
    'status' => 'required|in:pending,confirmed,cancelled',
]);

$booking = $db->one(
    'SELECT b.*, r.room_number FROM room_bookings b JOIN rooms r ON r.id = b.room_id WHERE b.id = ?',
    [(int) $data['id']]
);

if ($booking === null) {
    fail('Booking not found.', 404);
}

if ($data['status'] === 'cancelled') {
    $result = cancel_booking((int) $data['id'], null, true);
    ok($result, 'Booking ' . $result['reference'] . ' cancelled.');
}

$db->exec('UPDATE room_bookings SET status = ? WHERE id = ?', [$data['status'], (int) $data['id']]);
sync_room((int) $booking['room_id']);

$account = $db->one('SELECT id FROM users WHERE student_record_id = ?', [(int) $booking['student_id']]);
if ($account !== null) {
    notify_user(
        (int) $account['id'],
        'booking',
        'Booking ' . $data['status'],
        sprintf(
            'Booking %s for room %s is now %s.',
            $booking['booking_reference'],
            $booking['room_number'],
            $data['status']
        ),
        'bookings'
    );
}

audit_log('booking.status', 'room_bookings', (int) $data['id'], ['status' => $data['status']]);

ok(['id' => (int) $data['id'], 'status' => $data['status']], 'Booking marked as ' . $data['status'] . '.');
