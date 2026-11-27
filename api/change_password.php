<?php
declare(strict_types=1);

/**
 * POST api/change_password.php
 * Body: { current_password, new_password, confirm_password? }
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('POST');

$user = require_auth();

$data = validate(request_data(), [
    'current_password' => 'required|string|max:72',
    'new_password'     => 'required|string|min:8|max:72',
    'confirm_password' => 'nullable|string|max:72',
]);

if (!empty($data['confirm_password']) && $data['new_password'] !== $data['confirm_password']) {
    fail('The new passwords do not match.', 422);
}

if ($data['new_password'] === $data['current_password']) {
    fail('Choose a password that is different from your current one.', 422);
}

$hash = (string) db()->value('SELECT password_hash FROM users WHERE id = ?', [(int) $user['id']], '');

if (!password_verify((string) $data['current_password'], $hash)) {
    fail('Your current password is incorrect.', 422);
}

db()->exec(
    'UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
    [password_hash((string) $data['new_password'], PASSWORD_DEFAULT), (int) $user['id']]
);

audit_log('auth.password_change', 'users', (int) $user['id']);

ok(null, 'Password updated. Use the new password next time you sign in.');
