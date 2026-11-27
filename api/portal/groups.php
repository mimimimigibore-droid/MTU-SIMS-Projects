<?php
declare(strict_types=1);

/**
 * GET  api/portal/groups.php — study groups with membership state
 * POST api/portal/groups.php — action=create|join|leave
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'POST');

$user = require_portal_auth();
$db = portal_db();
$userId = (int) $user['id'];

if (request_method() === 'GET') {
    $rows = $db->all(
        'SELECT g.id, g.name, g.description, g.course_id, g.max_members, g.meeting_time, g.location,
                g.created_at, c.course_code, c.course_name,
                CONCAT(u.first_name, " ", u.last_name) AS creator_name,
                (SELECT COUNT(*) FROM study_group_members m WHERE m.group_id = g.id) AS member_count,
                EXISTS(SELECT 1 FROM study_group_members mine WHERE mine.group_id = g.id AND mine.user_id = ?) AS joined
           FROM study_groups g
           LEFT JOIN courses c ON c.id = g.course_id
           LEFT JOIN portal_users u ON u.id = g.created_by
          ORDER BY g.meeting_time IS NULL, g.meeting_time, g.name',
        [$userId]
    );

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['course_id'] = $row['course_id'] !== null ? (int) $row['course_id'] : null;
        $row['max_members'] = (int) $row['max_members'];
        $row['member_count'] = (int) $row['member_count'];
        $row['joined'] = (bool) $row['joined'];
        $row['is_full'] = $row['member_count'] >= $row['max_members'];

        $row['members'] = $db->all(
            'SELECT pu.id, CONCAT(pu.first_name, " ", pu.last_name) AS name, pu.avatar_url
               FROM study_group_members m
               JOIN portal_users pu ON pu.id = m.user_id
              WHERE m.group_id = ?
              ORDER BY m.joined_at
              LIMIT 12',
            [$row['id']]
        );
    }
    unset($row);

    ok($rows);
}

$action = (string) input('action', 'join');

/* ---------------------------------------------------------------- create */

if ($action === 'create') {
    $data = validate(request_data(), [
        'name'         => 'required|string|max:150',
        'description'  => 'nullable|string|max:2000',
        'course_id'    => 'nullable|integer|min:1',
        'max_members'  => 'nullable|integer|min:2|max:50',
        'meeting_time' => 'nullable|string|max:30',
        'location'     => 'nullable|string|max:100',
    ]);

    if ($data['course_id'] !== null) {
        portal_require_course($user, (int) $data['course_id']);
    }

    $groupId = $db->transaction(function (Database $db) use ($data, $userId): int {
        $id = $db->insert(
            'INSERT INTO study_groups (name, description, course_id, max_members, meeting_time, location, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $data['name'],
                $data['description'],
                $data['course_id'] !== null ? (int) $data['course_id'] : null,
                $data['max_members'] ?? 10,
                portal_datetime($data['meeting_time']),
                $data['location'],
                $userId,
            ]
        );

        $db->exec('INSERT INTO study_group_members (group_id, user_id) VALUES (?, ?)', [$id, $userId]);

        return $id;
    });

    ok(['id' => $groupId], 'Study group created.', 201);
}

/* ------------------------------------------------------------------ join */

if ($action === 'join') {
    $data = validate(request_data(), [
        'group_id' => 'required|integer|min:1',
    ]);

    $group = $db->one(
        'SELECT g.*, (SELECT COUNT(*) FROM study_group_members m WHERE m.group_id = g.id) AS member_count
           FROM study_groups g WHERE g.id = ?',
        [(int) $data['group_id']]
    );

    if ($group === null) {
        fail('Study group not found.', 404);
    }

    $already = $db->one(
        'SELECT id FROM study_group_members WHERE group_id = ? AND user_id = ?',
        [(int) $group['id'], $userId]
    );

    if ($already !== null) {
        ok(['group_id' => (int) $group['id'], 'joined' => true], 'You are already a member.');
    }

    if ((int) $group['member_count'] >= (int) $group['max_members']) {
        fail('That study group is full.', 409);
    }

    $db->exec('INSERT INTO study_group_members (group_id, user_id) VALUES (?, ?)', [(int) $group['id'], $userId]);

    ok(['group_id' => (int) $group['id'], 'joined' => true], 'Joined ' . $group['name'] . '.');
}

/* ----------------------------------------------------------------- leave */

if ($action === 'leave') {
    $data = validate(request_data(), [
        'group_id' => 'required|integer|min:1',
    ]);

    $group = $db->one('SELECT id, name, created_by FROM study_groups WHERE id = ?', [(int) $data['group_id']]);

    if ($group === null) {
        fail('Study group not found.', 404);
    }

    $db->exec('DELETE FROM study_group_members WHERE group_id = ? AND user_id = ?', [(int) $group['id'], $userId]);

    // Groups created by a user who leaves are handed over rather than deleted
    // so other members keep their meeting schedule.
    if ((int) $group['created_by'] === $userId) {
        $next = $db->one(
            'SELECT user_id FROM study_group_members WHERE group_id = ? ORDER BY joined_at LIMIT 1',
            [(int) $group['id']]
        );

        $db->exec(
            'UPDATE study_groups SET created_by = ? WHERE id = ?',
            [$next['user_id'] ?? null, (int) $group['id']]
        );
    }

    ok(['group_id' => (int) $group['id'], 'joined' => false], 'You left ' . $group['name'] . '.');
}

fail('Unknown action. Use create, join or leave.', 422);
