<?php
declare(strict_types=1);

/**
 * GET   api/admin/registrations.php — paginated registrations with filters
 * PATCH api/admin/registrations.php — { id, status, note? }
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');
require_staff();

$db = db();

if (request_method() === 'GET') {
    [$page, $perPage, $offset] = pagination(20);

    $search = trim((string) query('q', ''));
    $status = trim((string) query('status', ''));
    $semester = query('semester');

    $where = ['1 = 1'];
    $params = [];

    if ($search !== '') {
        $where[] = '(s.first_name LIKE ? OR s.last_name LIKE ? OR s.email LIKE ? OR s.student_number LIKE ?)';
        $term = '%' . $search . '%';
        array_push($params, $term, $term, $term, $term);
    }

    if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
        $where[] = 'r.status = ?';
        $params[] = $status;
    }

    if ($semester !== null && $semester !== '') {
        $where[] = 'r.semester = ?';
        $params[] = (int) $semester;
    }

    $clause = implode(' AND ', $where);

    $total = (int) $db->value("SELECT COUNT(*) FROM student_registrations r JOIN students s ON s.id = r.student_id WHERE {$clause}", $params, 0);

    $rows = $db->all(
        "SELECT r.id, r.level, r.semester, r.academic_year, r.status, r.note,
                r.registration_date, r.reviewed_at,
                s.id AS student_id, s.student_number, s.first_name, s.last_name, s.email, s.phone,
                d.id AS department_id, d.name AS department_name, d.code AS department_code,
                p.id AS program_id, p.name AS program_name, p.code AS program_code,
                reviewer.first_name AS reviewer_first, reviewer.last_name AS reviewer_last
           FROM student_registrations r
           JOIN students s ON s.id = r.student_id
           JOIN departments d ON d.id = r.department_id
           JOIN programs p ON p.id = r.program_id
           LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by
          WHERE {$clause}
          ORDER BY FIELD(r.status, 'pending', 'approved', 'rejected'), r.registration_date DESC
          LIMIT {$perPage} OFFSET {$offset}",
        $params
    );

    json_response([
        'success' => true,
        'data'    => $rows,
        'total'   => $total,
        'page'    => $page,
        'per_page' => $perPage,
    ]);
}

$data = validate(request_data(), [
    'id'     => 'required|integer|min:1',
    'status' => 'required|in:pending,approved,rejected',
    'note'   => 'nullable|string|max:255',
]);

$result = set_registration_status((int) $data['id'], $data['status'], $data['note'] ?? null);

ok($result, 'Registration ' . $data['status'] . '.');
