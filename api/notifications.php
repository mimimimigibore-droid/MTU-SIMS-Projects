<?php
declare(strict_types=1);

/**
 * GET  api/notifications.php — list notifications (and the unread count)
 * POST api/notifications.php — { id } or { all: true } to mark as read
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET', 'POST');

$user = require_auth();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $limit = min(100, max(1, (int) query('limit', 30)));
    $unreadOnly = filter_var(query('unread', false), FILTER_VALIDATE_BOOLEAN);

    $sql = 'SELECT id, type, title, message, link, is_read, created_at
              FROM notifications
             WHERE user_id = ?';

    if ($unreadOnly) {
        $sql .= ' AND is_read = 0';
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT {$limit}";

    $rows = db()->all($sql, [$userId]);
    $unread = (int) db()->value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId], 0);

    json_response([
        'success' => true,
        'data'    => $rows,
        'unread'  => $unread,
    ]);
}

$payload = request_data();

if (!empty($payload['all'])) {
    db()->exec('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$userId]);
    ok(['unread' => 0], 'All notifications marked as read.');
}

$data = validate($payload, [
    'id' => 'required|integer|min:1',
]);

db()->exec('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [(int) $data['id'], $userId]);

$unread = (int) db()->value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId], 0);
ok(['unread' => $unread], 'Notification marked as read.');
