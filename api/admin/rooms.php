<?php
declare(strict_types=1);

/**
 * GET    api/admin/rooms.php — rooms with live occupancy
 * POST   api/admin/rooms.php — create a room
 * PATCH  api/admin/rooms.php — update capacity / type / availability
 * DELETE api/admin/rooms.php — remove an empty room
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH', 'DELETE');
require_staff();

$db = db();

if (request_method() === 'GET') {
    $dormitoryId = query('dormitory_id');
    $search = trim((string) query('q', ''));

    $sql = 'SELECT r.*, d.name AS dormitory_name, d.code AS dormitory_code, d.type AS dormitory_type,
                   (r.capacity - r.current_occupancy) AS free_beds
              FROM rooms r
              JOIN dormitories d ON d.id = r.dormitory_id
             WHERE 1 = 1';
    $params = [];

    if ($dormitoryId !== null && $dormitoryId !== '') {
        $sql .= ' AND r.dormitory_id = ?';
        $params[] = (int) $dormitoryId;
    }

    if ($search !== '') {
        $sql .= ' AND r.room_number LIKE ?';
        $params[] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY d.name, r.room_number';

    ok($db->all($sql, $params));
}

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'dormitory_id' => 'required|integer|min:1',
        'room_number'  => 'required|string|max:20',
        'capacity'     => 'required|integer|min:1|max:10',
        'room_type'    => 'required|in:single,double,suite',
        'is_available' => 'nullable|bool',
    ]);

    $dormitory = $db->one('SELECT id FROM dormitories WHERE id = ?', [(int) $data['dormitory_id']]);
    if ($dormitory === null) {
        fail('Dormitory not found.', 404);
    }

    $exists = $db->one(
        'SELECT id FROM rooms WHERE dormitory_id = ? AND UPPER(room_number) = ?',
        [(int) $data['dormitory_id'], strtoupper((string) $data['room_number'])]
    );

    if ($exists !== null) {
        fail('That room number already exists in this dormitory.', 409);
    }

    $roomId = $db->insert(
        'INSERT INTO rooms (dormitory_id, room_number, capacity, room_type, is_available)
         VALUES (?, ?, ?, ?, ?)',
        [
            (int) $data['dormitory_id'],
            strtoupper((string) $data['room_number']),
            (int) $data['capacity'],
            $data['room_type'],
            $data['is_available'] === false ? 0 : 1,
        ]
    );

    refresh_dormitory_totals((int) $data['dormitory_id']);
    audit_log('room.create', 'rooms', $roomId);

    ok(['id' => $roomId], 'Room created.');
}

if (request_method() === 'PATCH') {
    $data = validate(request_data(), [
        'id'           => 'required|integer|min:1',
        'capacity'     => 'nullable|integer|min:1|max:10',
        'room_type'    => 'nullable|in:single,double,suite',
        'is_available' => 'nullable|bool',
    ]);

    $room = $db->one('SELECT * FROM rooms WHERE id = ?', [(int) $data['id']]);
    if ($room === null) {
        fail('Room not found.', 404);
    }

    if ($data['capacity'] !== null && (int) $data['capacity'] < (int) $room['current_occupancy']) {
        fail('Capacity cannot be lower than the ' . $room['current_occupancy'] . ' students already in this room.', 422);
    }

    $fields = [];
    $params = [];

    foreach (['capacity', 'room_type'] as $field) {
        if ($data[$field] !== null) {
            $fields[] = "{$field} = ?";
            $params[] = $data[$field];
        }
    }

    if (array_key_exists('is_available', $data) && $data['is_available'] !== null) {
        $fields[] = 'is_available = ?';
        $params[] = $data['is_available'] ? 1 : 0;
    }

    if ($fields === []) {
        fail('Nothing to update.', 422);
    }

    $params[] = (int) $data['id'];
    $db->exec('UPDATE rooms SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

    refresh_dormitory_totals((int) $room['dormitory_id']);
    sync_room((int) $room['id']);
    audit_log('room.update', 'rooms', (int) $room['id']);

    ok(['id' => (int) $room['id']], 'Room updated.');
}

$payload = request_data();
$roomId = (int) ($payload['id'] ?? query('id', 0));

if ($roomId < 1) {
    fail('A room id is required.', 422);
}

$room = $db->one('SELECT * FROM rooms WHERE id = ?', [$roomId]);
if ($room === null) {
    fail('Room not found.', 404);
}

$active = (int) $db->value(
    "SELECT COUNT(*) FROM room_bookings WHERE room_id = ? AND status IN ('pending', 'confirmed')",
    [$roomId],
    0
);

if ($active > 0) {
    fail('This room still has ' . $active . ' active booking(s). Cancel them first.', 409);
}

$db->exec('DELETE FROM rooms WHERE id = ?', [$roomId]);
refresh_dormitory_totals((int) $room['dormitory_id']);
audit_log('room.delete', 'rooms', $roomId, ['room_number' => $room['room_number']]);

ok(['id' => $roomId], 'Room deleted.');
