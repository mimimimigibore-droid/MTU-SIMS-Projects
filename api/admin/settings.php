<?php
declare(strict_types=1);

/**
 * GET   api/admin/settings.php — platform settings
 * PATCH api/admin/settings.php — update one or more settings
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');
require_admin();

$allowed = ['registration_open', 'portal_signup_open', 'library_max_books', 'library_loan_days', 'support_email'];

$db = db();

if (request_method() === 'GET') {
    $rows = $db->all('SELECT setting_key, setting_value, updated_at FROM settings ORDER BY setting_key');

    $settings = [];
    foreach ($rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }

    ok([
        'settings'        => $settings,
        'allowed_keys'    => $allowed,
        'departments'     => $db->all('SELECT id, name, code FROM departments ORDER BY name'),
        'audit_log'       => $db->all(
            'SELECT a.id, a.action, a.entity, a.entity_id, a.ip_address, a.created_at,
                    u.first_name, u.last_name
               FROM audit_log a
               LEFT JOIN users u ON u.id = a.user_id
              ORDER BY a.created_at DESC
              LIMIT 20'
        ),
    ]);
}

$payload = request_data();
$updates = $payload['settings'] ?? $payload;

if (!is_array($updates) || $updates === []) {
    fail('Provide a settings object to update.', 422);
}

$applied = [];

foreach ($updates as $key => $value) {
    if (!in_array($key, $allowed, true)) {
        continue;
    }

    if ($key === 'support_email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
        fail('Support email must be a valid email address.', 422);
    }

    if (in_array($key, ['library_max_books', 'library_loan_days'], true) && (!is_numeric($value) || (int) $value < 1)) {
        fail($key . ' must be a positive number.', 422);
    }

    $db->exec(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
        [$key, (string) $value]
    );

    $applied[$key] = (string) $value;
}

if ($applied === []) {
    fail('No recognised settings were supplied.', 422);
}

audit_log('settings.update', 'settings', null, $applied);

ok(['updated' => $applied], 'Settings saved.');
