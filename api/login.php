<?php
declare(strict_types=1);

/**
 * POST api/login.php
 * Body: { email, password, remember? }
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('POST');

$data = validate(request_data(), [
    'email'    => 'required|email|max:150',
    'password' => 'required|string|max:72',
    'remember' => 'nullable|bool',
]);

$email = strtolower((string) $data['email']);
$user = db()->one('SELECT * FROM users WHERE email = ?', [$email]);

if ($user === null) {
    // Keep the timing similar to the "wrong password" path.
    usleep(200000);
    fail('Invalid email or password.', 401);
}

if (!(int) $user['is_active']) {
    fail('This account has been deactivated. Contact the administrator.', 403);
}

if (login_is_locked($user)) {
    fail('Too many failed attempts. Try again in ' . LOCKOUT_MINUTES . ' minutes.', 429);
}

if (!password_verify((string) $data['password'], $user['password_hash'])) {
    record_failed_login((int) $user['id']);
    fail('Invalid email or password.', 401);
}

if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
    db()->exec('UPDATE users SET password_hash = ? WHERE id = ?', [
        password_hash((string) $data['password'], PASSWORD_DEFAULT),
        (int) $user['id'],
    ]);
}

db()->exec('UPDATE users SET last_login = NOW(), failed_attempts = 0, locked_until = NULL WHERE id = ?', [(int) $user['id']]);
clear_login_attempts((int) $user['id']);

login_user($user);

if (!empty($data['remember'])) {
    // Extend the session cookie so the browser keeps the login after a restart.
    setcookie(session_name(), session_id(), [
        'expires'  => time() + 30 * 86400,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

$user['last_login'] = date('Y-m-d H:i:s');
audit_log('auth.login', 'users', (int) $user['id']);

ok(
    ['user' => sims_user_payload($user, csrf_token())],
    'Welcome back, ' . $user['first_name'] . '.'
);
