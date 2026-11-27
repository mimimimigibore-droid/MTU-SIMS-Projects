<?php
declare(strict_types=1);

/**
 * GET  api/portal/notifications.php — inbox for the signed-in portal user
 * POST api/portal/notifications.php — mark one notification (id) or all as read
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $limit = min(100, max(1, (int) query('limit', 30)));

    $rows = $db->all(
        "SELECT id, type, title, message, link, is_read, created_at
           FROM notifications
          WHERE user_id = ?
          ORDER BY created_at DESC
          LIMIT {$limit}",
        [$userId]
    );

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['is_read'] = (bool) $row['is_read'];
    }
    unset($row);

    $unread = (int) $db->value(
        'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
        [$userId],
        0
    );

    json_response(['success' => true, 'data' => $rows, 'unread' => $unread]);
}

if (input_bool('all')) {
    $db->exec('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$userId]);
} else {
    $data = validate(request_data(), [
        'id' => 'required|integer|min:1',
    ]);

    $db->exec(
        'UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?',
        [(int) $data['id'], $userId]
    );
}

$unread = (int) $db->value(
    'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
    [$userId],
    0
);

ok(['unread' => $unread], 'Notifications marked as read.');
