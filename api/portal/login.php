<?php
declare(strict_types=1);

/**
 * POST api/portal/login.php — EduConnect sign in.
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('POST');

$data = validate(request_data(), [
    'email'    => 'required|email|max:150',
    'password' => 'required|string|max:72',
]);

$db = portal_db();
$email = strtolower((string) $data['email']);

$user = $db->one('SELECT * FROM portal_users WHERE email = ?', [$email]);

if ($user === null) {
    usleep(200000);
    fail('The email address or password is incorrect.', 401);
}

if (!(int) $user['is_active']) {
    fail('This account has been deactivated. Please contact the ICT office.', 403);
}

if (portal_login_is_locked($user)) {
    fail('Too many failed attempts. Try again after ' . date('H:i', strtotime((string) $user['locked_until'])) . '.', 429);
}

if (!password_verify((string) $data['password'], (string) $user['password_hash'])) {
    record_failed_portal_login((int) $user['id']);
    usleep(200000);
    fail('The email address or password is incorrect.', 401);
}

if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
    $db->exec(
        'UPDATE portal_users SET password_hash = ? WHERE id = ?',
        [password_hash((string) $data['password'], PASSWORD_DEFAULT), (int) $user['id']]
    );
}

clear_portal_login_attempts((int) $user['id']);
$db->exec('UPDATE portal_users SET last_login = NOW() WHERE id = ?', [(int) $user['id']]);

portal_login_user($user);

ok(
    ['user' => portal_user_payload($user, csrf_token())],
    'Welcome back, ' . $user['first_name'] . '.'
);
