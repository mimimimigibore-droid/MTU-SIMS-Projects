<?php
declare(strict_types=1);

/**
 * GET api/admin/stats.php — headline numbers for the admin console.
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('GET');
require_staff();

$db = db();

$studentsTotal = (int) $db->value('SELECT COUNT(*) FROM students', [], 0);
$roomsTotal = (int) $db->value('SELECT COUNT(*) FROM rooms', [], 0);
$bedsTotal = (int) $db->value('SELECT COALESCE(SUM(capacity), 0) FROM rooms', [], 0);
$bedsTaken = (int) $db->value('SELECT COALESCE(SUM(current_occupancy), 0) FROM rooms', [], 0);

ok([
    'students' => [
        'total'      => $studentsTotal,
        'pending'    => (int) $db->value("SELECT COUNT(*) FROM students WHERE status = 'pending'", [], 0),
        'approved'   => (int) $db->value("SELECT COUNT(*) FROM students WHERE status = 'approved'", [], 0),
        'rejected'   => (int) $db->value("SELECT COUNT(*) FROM students WHERE status = 'rejected'", [], 0),
        'this_month' => (int) $db->value('SELECT COUNT(*) FROM students WHERE YEAR(registration_date) = YEAR(CURDATE()) AND MONTH(registration_date) = MONTH(CURDATE())', [], 0),
    ],
    'registrations' => [
        'total'    => (int) $db->value('SELECT COUNT(*) FROM student_registrations', [], 0),
        'pending'  => (int) $db->value("SELECT COUNT(*) FROM student_registrations WHERE status = 'pending'", [], 0),
        'approved' => (int) $db->value("SELECT COUNT(*) FROM student_registrations WHERE status = 'approved'", [], 0),
        'rejected' => (int) $db->value("SELECT COUNT(*) FROM student_registrations WHERE status = 'rejected'", [], 0),
    ],
    'bookings' => [
        'total'     => (int) $db->value('SELECT COUNT(*) FROM room_bookings', [], 0),
        'pending'   => (int) $db->value("SELECT COUNT(*) FROM room_bookings WHERE status = 'pending'", [], 0),
        'confirmed' => (int) $db->value("SELECT COUNT(*) FROM room_bookings WHERE status = 'confirmed'", [], 0),
        'cancelled' => (int) $db->value("SELECT COUNT(*) FROM room_bookings WHERE status = 'cancelled'", [], 0),
    ],
    'rooms' => [
        'total'          => $roomsTotal,
        'available'      => (int) $db->value('SELECT COUNT(*) FROM rooms WHERE is_available = 1 AND current_occupancy < capacity', [], 0),
        'full'           => (int) $db->value('SELECT COUNT(*) FROM rooms WHERE current_occupancy >= capacity', [], 0),
        'beds'           => $bedsTotal,
        'beds_taken'     => $bedsTaken,
        'occupancy_rate' => $bedsTotal > 0 ? round(($bedsTaken / $bedsTotal) * 100, 1) : 0.0,
    ],
    'dormitories' => (int) $db->value('SELECT COUNT(*) FROM dormitories WHERE is_active = 1', [], 0),
    'users' => [
        'total'   => (int) $db->value('SELECT COUNT(*) FROM users', [], 0),
        'admins'  => (int) $db->value("SELECT COUNT(*) FROM users WHERE role = 'admin'", [], 0),
        'staff'   => (int) $db->value("SELECT COUNT(*) FROM users WHERE role = 'staff'", [], 0),
        'students' => (int) $db->value("SELECT COUNT(*) FROM users WHERE role = 'student'", [], 0),
    ],
    'library' => [
        'books'        => (int) $db->value('SELECT COALESCE(SUM(total_copies), 0) FROM library_books', [], 0),
        'active_loans' => (int) $db->value("SELECT COUNT(*) FROM library_loans WHERE status = 'active'", [], 0),
        'overdue'      => (int) $db->value("SELECT COUNT(*) FROM library_loans WHERE status = 'active' AND due_at < CURDATE()", [], 0),
    ],
    'recent_registrations' => $db->all(
        'SELECT r.id, r.semester, r.academic_year, r.status, r.registration_date,
                s.student_number, s.first_name, s.last_name,
                d.name AS department_name, p.name AS program_name
           FROM student_registrations r
           JOIN students s ON s.id = r.student_id
           JOIN departments d ON d.id = r.department_id
           JOIN programs p ON p.id = r.program_id
          ORDER BY r.registration_date DESC
          LIMIT 5'
    ),
    'recent_bookings' => $db->all(
        'SELECT b.id, b.booking_reference, b.status, b.booking_date,
                s.student_number, s.first_name, s.last_name,
                r.room_number, d.name AS dormitory_name
           FROM room_bookings b
           JOIN students s ON s.id = b.student_id
           JOIN rooms r ON r.id = b.room_id
           JOIN dormitories d ON d.id = b.dormitory_id
          ORDER BY b.booking_date DESC
          LIMIT 5'
    ),
    'monthly_registrations' => $db->all(
        "SELECT DATE_FORMAT(registration_date, '%Y-%m') AS month, COUNT(*) AS total
           FROM students
          WHERE registration_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
          GROUP BY month
          ORDER BY month"
    ),
]);
