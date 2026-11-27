<?php
declare(strict_types=1);

/**
 * GET   api/portal/messages.php — inbox, sent box or a two-way thread
 * POST  api/portal/messages.php — send a message
 * PATCH api/portal/messages.php — mark a message or a whole thread as read
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST', 'PATCH');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $box = (string) query('box', 'inbox');
    $with = (int) query('with', 0);

    if ($box === 'thread' || $with > 0) {
        $other = $db->one(
            'SELECT id, student_id, email, first_name, last_name, role, department, avatar_url
               FROM portal_users WHERE id = ?',
            [$with]
        );

        if ($other === null) {
            fail('That person could not be found.', 404);
        }

        $messages = $db->all(
            'SELECT id, sender_id, receiver_id, subject, message, is_read, sent_at
               FROM messages
              WHERE (sender_id = ? AND receiver_id = ?)
                 OR (sender_id = ? AND receiver_id = ?)
              ORDER BY sent_at ASC
              LIMIT 300',
            [$userId, $with, $with, $userId]
        );

        $db->exec(
            'UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND sender_id = ? AND is_read = 0',
            [$userId, $with]
        );

        ok([
            'with'     => [
                'id'         => (int) $other['id'],
                'student_id' => $other['student_id'],
                'full_name'  => trim($other['first_name'] . ' ' . $other['last_name']),
                'role'       => $other['role'],
                'department' => $other['department'],
                'avatar_url' => $other['avatar_url'],
            ],
            'messages' => $messages,
        ]);
    }

    if ($box === 'recipients') {
        $rows = $db->all(
            'SELECT id, student_id, first_name, last_name, role, department, avatar_url
               FROM portal_users
              WHERE is_active = 1 AND id <> ?
              ORDER BY FIELD(role, "instructor", "admin", "student"), first_name, last_name
              LIMIT 100',
            [$userId]
        );

        foreach ($rows as &$row) {
            $row['full_name'] = trim($row['first_name'] . ' ' . $row['last_name']);
        }
        unset($row);

        ok($rows);
    }

    $isSent = $box === 'sent';

    $rows = $db->all(
        'SELECT m.id, m.sender_id, m.receiver_id, m.subject, m.message, m.is_read, m.sent_at,
                CONCAT(s.first_name, " ", s.last_name) AS sender_name,
                CONCAT(r.first_name, " ", r.last_name) AS receiver_name,
                s.role AS sender_role, r.role AS receiver_role
           FROM messages m
           JOIN portal_users s ON s.id = m.sender_id
           JOIN portal_users r ON r.id = m.receiver_id
          WHERE m.' . ($isSent ? 'sender_id' : 'receiver_id') . ' = ?
          ORDER BY m.sent_at DESC
          LIMIT 100',
        [$userId]
    );

    $unread = (int) $db->value(
        'SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0',
        [$userId],
        0
    );

    json_response(['success' => true, 'box' => $isSent ? 'sent' : 'inbox', 'data' => $rows, 'unread' => $unread]);
}

if (request_method() === 'POST') {
    $data = validate(request_data(), [
        'receiver_id' => 'required|integer|min:1',
        'subject'     => 'nullable|string|max:200',
        'message'     => 'required|string|max:10000',
    ]);

    $receiver = $db->one('SELECT id, first_name FROM portal_users WHERE id = ? AND is_active = 1', [(int) $data['receiver_id']]);

    if ($receiver === null) {
        fail('That recipient is not available.', 404);
    }

    if ((int) $receiver['id'] === $userId) {
        fail('You cannot send a message to yourself.', 422);
    }

    $id = $db->insert(
        'INSERT INTO messages (sender_id, receiver_id, subject, message) VALUES (?, ?, ?, ?)',
        [$userId, (int) $receiver['id'], $data['subject'], $data['message']]
    );

    ok(['id' => $id], 'Message sent to ' . $receiver['first_name'] . '.', 201);
}

/* PATCH */

$with = (int) input('with', 0);

if ($with > 0) {
    $db->exec(
        'UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND sender_id = ? AND is_read = 0',
        [$userId, $with]
    );

    ok(['with' => $with], 'Conversation marked as read.');
}

$data = validate(request_data(), [
    'id' => 'required|integer|min:1',
]);

$db->exec('UPDATE messages SET is_read = 1 WHERE id = ? AND receiver_id = ?', [(int) $data['id'], $userId]);

ok(['id' => (int) $data['id']], 'Message marked as read.');
