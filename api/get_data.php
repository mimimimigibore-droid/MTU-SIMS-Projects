<?php
declare(strict_types=1);

/**
 * GET api/get_data.php?action=...
 *
 * Public reference data used by the marketing site and the registration form.
 * Actions: departments, programs, dormitories, library_books, campus_images,
 *          room_availability, stats
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET');

$action = (string) query('action', '');
$db = db();

switch ($action) {
    case 'departments':
        $rows = $db->all(
            'SELECT d.id, d.name, d.code, d.college, d.description, d.head_name, d.contact_email,
                    (SELECT COUNT(*) FROM programs p WHERE p.department_id = d.id) AS program_count
               FROM departments d
              ORDER BY d.name'
        );
        ok($rows);

        // no break — ok() exits.

    case 'programs':
        $departmentId = query('department_id');
        $departmentCode = query('department');

        if ($departmentCode !== null && $departmentCode !== '') {
            $departmentId = $db->value('SELECT id FROM departments WHERE UPPER(code) = ?', [strtoupper((string) $departmentCode)], 0);
        }

        if ($departmentId !== null && $departmentId !== '') {
            $rows = $db->all(
                'SELECT p.id, p.name, p.code, p.duration_years, p.department_id, d.name AS department_name
                   FROM programs p
                   JOIN departments d ON d.id = p.department_id
                  WHERE p.department_id = ?
                  ORDER BY p.name',
                [(int) $departmentId]
            );
        } else {
            $rows = $db->all(
                'SELECT p.id, p.name, p.code, p.duration_years, p.department_id, d.name AS department_name
                   FROM programs p
                   JOIN departments d ON d.id = p.department_id
                  ORDER BY d.name, p.name'
            );
        }
        ok($rows);

    case 'dormitories':
        $rows = $db->all(
            'SELECT d.*,
                    COUNT(r.id) AS room_count,
                    COALESCE(SUM(CASE WHEN r.is_available = 1 AND r.current_occupancy < r.capacity THEN 1 ELSE 0 END), 0) AS available_rooms,
                    COALESCE(SUM(r.current_occupancy), 0) AS occupied_beds,
                    COALESCE(SUM(r.capacity), 0) AS total_beds
               FROM dormitories d
               LEFT JOIN rooms r ON r.dormitory_id = d.id
              WHERE d.is_active = 1
              GROUP BY d.id
              ORDER BY d.name'
        );

        foreach ($rows as &$row) {
            $row['total_beds'] = (int) $row['total_beds'];
            $row['occupied_beds'] = (int) $row['occupied_beds'];
            $row['available_beds'] = max(0, $row['total_beds'] - $row['occupied_beds']);
        }
        unset($row);

        ok($rows);

    case 'library_books':
        $search = trim((string) query('q', ''));
        $category = trim((string) query('category', ''));
        $limit = min(100, max(1, (int) query('limit', 20)));
        $offset = max(0, (int) query('offset', 0));

        $where = ['1 = 1'];
        $params = [];

        if ($search !== '') {
            $where[] = '(lb.title LIKE ? OR lb.author LIKE ? OR lb.isbn LIKE ?)';
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term);
        }

        if ($category !== '') {
            $where[] = 'lb.category = ?';
            $params[] = $category;
        }

        $clause = implode(' AND ', $where);

        $total = (int) $db->value("SELECT COUNT(*) FROM library_books lb WHERE {$clause}", $params, 0);

        $rows = $db->all(
            "SELECT lb.*, d.name AS department_name
               FROM library_books lb
               LEFT JOIN departments d ON d.id = lb.department_id
              WHERE {$clause}
              ORDER BY lb.title
              LIMIT {$limit} OFFSET {$offset}",
            $params
        );

        json_response([
            'success' => true,
            'data'    => $rows,
            'total'   => $total,
            'limit'   => $limit,
            'offset'  => $offset,
        ]);

    case 'campus_images':
        $category = trim((string) query('category', ''));
        $limit = min(50, max(1, (int) query('limit', 20)));

        if ($category !== '') {
            $rows = $db->all(
                "SELECT * FROM campus_images WHERE is_active = 1 AND category = ? ORDER BY upload_date DESC LIMIT {$limit}",
                [$category]
            );
        } else {
            $rows = $db->all(
                "SELECT * FROM campus_images WHERE is_active = 1 ORDER BY upload_date DESC LIMIT {$limit}"
            );
        }
        ok($rows);

    case 'room_availability':
        $dormitoryId = query('dormitory_id');
        $availableOnly = filter_var(query('available', false), FILTER_VALIDATE_BOOLEAN);

        $sql = 'SELECT r.*, d.name AS dormitory_name, d.code AS dormitory_code, d.type AS dormitory_type
                  FROM rooms r
                  JOIN dormitories d ON d.id = r.dormitory_id
                 WHERE 1 = 1';
        $params = [];

        if ($dormitoryId !== null && $dormitoryId !== '') {
            $sql .= ' AND r.dormitory_id = ?';
            $params[] = (int) $dormitoryId;
        }

        if ($availableOnly) {
            $sql .= ' AND r.is_available = 1 AND r.current_occupancy < r.capacity';
        }

        $sql .= ' ORDER BY d.name, r.room_number';

        ok($db->all($sql, $params));

    case 'stats':
        ok([
            'students'       => (int) $db->value('SELECT COUNT(*) FROM students', [], 0),
            'departments'    => (int) $db->value('SELECT COUNT(*) FROM departments', [], 0),
            'programs'       => (int) $db->value('SELECT COUNT(*) FROM programs', [], 0),
            'dormitories'    => (int) $db->value('SELECT COUNT(*) FROM dormitories', [], 0),
            'beds'           => (int) $db->value('SELECT COALESCE(SUM(capacity), 0) FROM rooms', [], 0),
            'books'          => (int) $db->value('SELECT COALESCE(SUM(total_copies), 0) FROM library_books', [], 0),
            'available_beds' => (int) $db->value('SELECT COALESCE(SUM(capacity - current_occupancy), 0) FROM rooms WHERE is_available = 1', [], 0),
            'available_rooms' => (int) $db->value('SELECT COUNT(*) FROM rooms WHERE is_available = 1 AND current_occupancy < capacity', [], 0),
        ]);

    default:
        fail('Unknown action. Expected one of: departments, programs, dormitories, library_books, campus_images, room_availability, stats.', 400);
}
