<?php
declare(strict_types=1);

/**
 * GET   api/admin/users.php — staff and student accounts
 * POST  api/admin/users.php — create a staff or admin account
 * PATCH api/admin/users.php — update profile, role, status or password
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');
require_admin();

$db = db();
$me = auth_user();

if (request_method() === 'GET') {
    [$page, $perPage, $offset] = pagination(20);

    $search = trim((string) query('q', ''));
    $role = trim((string) query('role', ''));

    $where = ['1 = 1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR u.student_id LIKE ?)';
        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term, $term);
    }

    if (in_array($role, ['student', 'staff', 'admin'], true)) {
        $where[] = 'u.role = ?';
        $params[] = $role;
    }

    $clause = implode(' AND ', $where);
    $total = (int) $db->value("SELECT COUNT(*) FROM users u WHERE {$clause}", $params, 0);

    $rows = $db->all(
        "SELECT u.id, u.student_id, u.student_record_id, u.email, u.first_name, u.last_name, u.phone,
                u.role, u.is_active, u.last_login, u.created_at
           FROM users u
          WHERE {$clause}
          ORDER BY FIELD(u.role, 'admin', 'staff', 'student'), u.last_name, u.first_name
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

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'email'      => 'required|email|max:150',
        'first_name' => 'required|string|max:100',
        'last_name'  => 'required|string|max:100',
        'phone'      => 'nullable|string|max:20',
        'role'       => 'required|in:staff,admin',
        'password'   => 'required|string|min:8|max:72',
    ]);

    $email = strtolower((string) $data['email']);
    if ($db->one('SELECT id FROM users WHERE email = ?', [$email]) !== null) {
        fail('An account with that email already exists.', 409);
    }

    $id = $db->insert(
        'INSERT INTO users (email, password_hash, first_name, last_name, phone, role) VALUES (?, ?, ?, ?, ?, ?)',
        [
            $email,
            password_hash((string) $data['password'], PASSWORD_DEFAULT),
            $data['first_name'],
            $data['last_name'],
            $data['phone'],
            $data['role'],
        ]
    );

    audit_log('user.create', 'users', $id, ['role' => $data['role']]);

    ok(['id' => $id], ucfirst($data['role']) . ' account created.');
}

$data = validate(request_data(), [
    'id'         => 'required|integer|min:1',
    'first_name' => 'nullable|string|max:100',
    'last_name'  => 'nullable|string|max:100',
    'phone'      => 'nullable|string|max:20',
    'role'       => 'nullable|in:student,staff,admin',
    'is_active'  => 'nullable|bool',
    'password'   => 'nullable|string|min:8|max:72',
]);

$target = $db->one('SELECT * FROM users WHERE id = ?', [(int) $data['id']]);
if ($target === null) {
    fail('Account not found.', 404);
}

$isSelf = (int) $target['id'] === (int) $me['id'];

if ($isSelf && $data['is_active'] === false) {
    fail('You cannot deactivate your own account.', 422);
}

if ($isSelf && $data['role'] !== null && $data['role'] !== $target['role']) {
    fail('You cannot change your own role.', 422);
}

$fields = [];
$params = [];

foreach (['first_name', 'last_name', 'phone', 'role'] as $field) {
    if ($data[$field] !== null) {
        $fields[] = "{$field} = ?";
        $params[] = $data[$field];
    }
}

if ($data['is_active'] !== null) {
    $fields[] = 'is_active = ?';
    $params[] = $data['is_active'] ? 1 : 0;
}

if ($data['password'] !== null) {
    $fields[] = 'password_hash = ?';
    $params[] = password_hash((string) $data['password'], PASSWORD_DEFAULT);
    $fields[] = 'failed_attempts = 0';
    $fields[] = 'locked_until = NULL';
}

if ($fields === []) {
    fail('Nothing to update.', 422);
}

$params[] = (int) $target['id'];
$db->exec('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

audit_log('user.update', 'users', (int) $target['id'], ['self' => $isSelf]);

ok(['id' => (int) $target['id']], 'Account updated.');
