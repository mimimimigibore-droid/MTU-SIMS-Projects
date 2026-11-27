<?php
declare(strict_types=1);

/**
 * GET   api/admin/students.php  — paginated student directory
 * PATCH api/admin/students.php  — { id, status, note? }
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');
require_staff();

$db = db();

if (request_method() === 'GET') {
    [$page, $perPage, $offset] = pagination(20);

    $search = trim((string) query('q', ''));
    $status = trim((string) query('status', ''));

    $where = ['1 = 1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(s.first_name LIKE ? OR s.last_name LIKE ? OR s.email LIKE ? OR s.student_number LIKE ?)';
        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term, $term);
    }

    if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
        $where[] = 's.status = ?';
        $params[] = $status;
    }

    $clause = implode(' AND ', $where);

    $total = (int) $db->value("SELECT COUNT(*) FROM students s WHERE {$clause}", $params, 0);

    $rows = $db->all(
        "SELECT s.id, s.student_number, s.first_name, s.last_name, s.email, s.phone, s.gender,
                s.date_of_birth, s.address, s.emergency_contact, s.status, s.registration_date,
                u.id AS user_id, u.is_active, u.last_login,
                (SELECT COUNT(*) FROM student_registrations r WHERE r.student_id = s.id) AS registration_count,
                (SELECT COUNT(*) FROM room_bookings b WHERE b.student_id = s.id AND b.status IN ('pending','confirmed')) AS active_bookings
           FROM students s
           LEFT JOIN users u ON u.student_record_id = s.id
          WHERE {$clause}
          ORDER BY s.registration_date DESC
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
    'status' => 'required|in:pending,approved,rejected',
    'note'   => 'nullable|string|max:255',
]);

$student = $db->one('SELECT id, first_name, last_name, status FROM students WHERE id = ?', [(int) $data['id']]);
if ($student === null) {
    fail('Student not found.', 404);
}

$db->exec('UPDATE students SET status = ? WHERE id = ?', [$data['status'], (int) $data['id']]);

$account = $db->one('SELECT id FROM users WHERE student_record_id = ?', [(int) $data['id']]);
if ($account !== null) {
    notify_user(
        (int) $account['id'],
        'account',
        'Student record ' . $data['status'],
        'Your student record has been ' . $data['status'] . '.' . (!empty($data['note']) ? ' Note: ' . $data['note'] : ''),
        'profile'
    );
}

audit_log('student.status', 'students', (int) $data['id'], ['status' => $data['status']]);

ok(['id' => (int) $data['id'], 'status' => $data['status']], 'Student marked as ' . $data['status'] . '.');
