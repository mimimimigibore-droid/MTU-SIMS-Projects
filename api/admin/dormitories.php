<?php
declare(strict_types=1);

/**
 * GET   api/admin/dormitories.php — dormitories with live occupancy
 * POST  api/admin/dormitories.php — create
 * PATCH api/admin/dormitories.php — update
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');
require_staff();

$db = db();

if (request_method() === 'GET') {
    ok($db->all(
        'SELECT d.*,
                COUNT(r.id) AS room_count,
                COALESCE(SUM(r.capacity), 0) AS bed_count,
                COALESCE(SUM(r.current_occupancy), 0) AS occupied_beds,
                COALESCE(SUM(CASE WHEN r.is_available = 1 AND r.current_occupancy < r.capacity THEN 1 ELSE 0 END), 0) AS available_rooms
           FROM dormitories d
           LEFT JOIN rooms r ON r.dormitory_id = d.id
          GROUP BY d.id
          ORDER BY d.name'
    ));
}

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'name'          => 'required|string|max:100',
        'code'          => 'required|string|max:10',
        'type'          => 'required|in:male,female,mixed',
        'facilities'    => 'nullable|string|max:500',
        'warden_name'   => 'nullable|string|max:100',
        'contact_phone' => 'nullable|string|max:20',
        'semester_rate' => 'nullable|numeric|min:0',
        'year_rate'     => 'nullable|numeric|min:0',
    ]);

    $code = strtoupper((string) $data['code']);

    if ($db->one('SELECT id FROM dormitories WHERE UPPER(code) = ?', [$code]) !== null) {
        fail('A dormitory with that code already exists.', 409);
    }

    $id = $db->insert(
        'INSERT INTO dormitories (name, code, type, total_rooms, capacity, facilities, warden_name, contact_phone, semester_rate, year_rate)
         VALUES (?, ?, ?, 0, 0, ?, ?, ?, ?, ?)',
        [
            $data['name'],
            $code,
            $data['type'],
            $data['facilities'],
            $data['warden_name'],
            $data['contact_phone'],
            $data['semester_rate'],
            $data['year_rate'],
        ]
    );

    audit_log('dormitory.create', 'dormitories', $id);

    ok(['id' => $id], 'Dormitory created. Add rooms to open it for bookings.');
}

$data = validate(request_data(), [
    'id'            => 'required|integer|min:1',
    'name'          => 'nullable|string|max:100',
    'type'          => 'nullable|in:male,female,mixed',
    'facilities'    => 'nullable|string|max:500',
    'warden_name'   => 'nullable|string|max:100',
    'contact_phone' => 'nullable|string|max:20',
    'semester_rate' => 'nullable|numeric|min:0',
    'year_rate'     => 'nullable|numeric|min:0',
    'is_active'     => 'nullable|bool',
]);

$dormitory = $db->one('SELECT * FROM dormitories WHERE id = ?', [(int) $data['id']]);
if ($dormitory === null) {
    fail('Dormitory not found.', 404);
}

$fields = [];
$params = [];

foreach (['name', 'type', 'facilities', 'warden_name', 'contact_phone', 'semester_rate', 'year_rate'] as $field) {
    if ($data[$field] !== null) {
        $fields[] = "{$field} = ?";
        $params[] = $data[$field];
    }
}

if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
    $fields[] = 'is_active = ?';
    $params[] = $data['is_active'] ? 1 : 0;
}

if ($fields === []) {
    fail('Nothing to update.', 422);
}

$params[] = (int) $data['id'];
$db->exec('UPDATE dormitories SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

audit_log('dormitory.update', 'dormitories', (int) $data['id']);

ok(['id' => (int) $data['id']], 'Dormitory updated.');
