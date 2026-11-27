<?php
declare(strict_types=1);

/**
 * GET   api/portal/profile.php — EduConnect account details
 * PATCH api/portal/profile.php — update names/department or change password
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $enrolled = (int) $db->value(
        "SELECT COUNT(*) FROM enrollments WHERE student_id = ? AND status <> 'dropped'",
        [$userId],
        0
    );

    ok([
        'account'  => portal_user_payload($user, csrf_token()),
        'summary'  => [
            'enrolled_courses' => $enrolled,
            'gpa'              => $user['role'] === 'student' ? portal_gpa($userId)['gpa'] : null,
            'last_login'       => $db->value('SELECT last_login FROM portal_users WHERE id = ?', [$userId]),
        ],
    ]);
}

$data = validate(request_data(), [
    'first_name'       => 'nullable|string|max:100',
    'last_name'        => 'nullable|string|max:100',
    'department'       => 'nullable|string|max:100',
    'avatar_url'       => 'nullable|string|max:255',
    'current_password' => 'nullable|string|max:72',
    'new_password'     => 'nullable|string|min:8|max:72',
]);

$fields = [];
$params = [];

foreach (['first_name', 'last_name', 'department', 'avatar_url'] as $field) {
    if ($data[$field] !== null) {
        $fields[] = "{$field} = ?";
        $params[] = $data[$field];
    }
}

if ($data['new_password'] !== null) {
    if ($data['current_password'] === null) {
        fail('Enter your current password to set a new one.', 422);
    }

    $hash = (string) $db->value('SELECT password_hash FROM portal_users WHERE id = ?', [$userId], '');

    if (!password_verify((string) $data['current_password'], $hash)) {
        fail('Your current password is incorrect.', 403);
    }

    $fields[] = 'password_hash = ?';
    $params[] = password_hash((string) $data['new_password'], PASSWORD_DEFAULT);
}

if ($fields === []) {
    fail('Nothing to update.', 422);
}

$params[] = $userId;
$db->exec('UPDATE portal_users SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

$fresh = $db->one(
    'SELECT id, student_id, email, first_name, last_name, role, department, avatar_url
       FROM portal_users WHERE id = ?',
    [$userId]
);

ok(['account' => portal_user_payload($fresh, csrf_token())], 'Profile updated.');
