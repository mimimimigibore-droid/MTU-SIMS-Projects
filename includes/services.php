<?php
declare(strict_types=1);

/**
 * Domain services shared by the public endpoints and the admin console.
 *
 * Keeping registration, booking and notification rules here means the public
 * form, the dashboard and the admin actions all behave identically.
 */

function academic_year(?int $timestamp = null): string
{
    $timestamp = $timestamp ?? time();
    $year = (int) date('Y', $timestamp);
    $month = (int) date('n', $timestamp);

    // The academic year rolls over at the start of the August intake.
    return $month >= 8 ? $year . '/' . ($year + 1) : ($year - 1) . '/' . $year;
}

function current_semester(?int $timestamp = null): int
{
    $month = (int) date('n', $timestamp ?? time());

    return $month >= 8 || $month === 1 ? 1 : 2;
}

function semester_label(int|string|null $semester): string
{
    if (is_string($semester) && $semester !== '' && !ctype_digit($semester)) {
        return mb_substr(trim($semester), 0, 20);
    }

    $number = (int) $semester;
    if ($number < 1 || $number > 4) {
        $number = current_semester();
    }

    return academic_year() . ' S' . $number;
}

function find_department(string $value): array
{
    $value = trim($value);

    $department = ctype_digit($value)
        ? db()->one('SELECT * FROM departments WHERE id = ?', [(int) $value])
        : db()->one('SELECT * FROM departments WHERE UPPER(code) = ?', [strtoupper($value)]);

    if ($department === null) {
        throw new HttpException('The selected department could not be found.', 422);
    }

    return $department;
}

function find_program(string $value, ?int $departmentId = null): array
{
    $value = trim($value);

    if (ctype_digit($value)) {
        $program = db()->one('SELECT * FROM programs WHERE id = ?', [(int) $value]);
    } else {
        $program = db()->one('SELECT * FROM programs WHERE UPPER(code) = ?', [strtoupper($value)]);
    }

    if ($program === null) {
        throw new HttpException('The selected programme could not be found.', 422);
    }

    if ($departmentId !== null && (int) $program['department_id'] !== $departmentId) {
        throw new HttpException('That programme does not belong to the selected department.', 422);
    }

    return $program;
}

function find_dormitory(string $value): array
{
    $value = trim($value);
    $code = strtoupper($value);

    if (ctype_digit($value)) {
        $dormitory = db()->one('SELECT * FROM dormitories WHERE id = ?', [(int) $value]);
    } else {
        $dormitory = db()->one(
            'SELECT * FROM dormitories WHERE UPPER(code) IN (?, ?)',
            [$code, 'DORM-' . $code]
        );
    }

    if ($dormitory === null) {
        throw new HttpException('The selected dormitory could not be found.', 422);
    }

    return $dormitory;
}

function generate_booking_reference(string $dormitoryCode): string
{
    $prefix = 'MTU-' . strtoupper(substr($dormitoryCode, -1)) . '-';

    return $prefix . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
}

function setting(string $key, ?string $default = null): ?string
{
    $value = db()->value('SELECT setting_value FROM settings WHERE setting_key = ?', [$key]);

    return $value === null ? $default : (string) $value;
}

/**
 * @return array{0:int,1:int,2:int} page, per page, offset
 */
function pagination(int $defaultPerPage = 20): array
{
    $page = max(1, (int) query('page', 1));
    $perPage = min(100, max(1, (int) query('per_page', $defaultPerPage)));

    return [$page, $perPage, ($page - 1) * $perPage];
}

function refresh_dormitory_totals(int $dormitoryId): void
{
    db()->exec(
        'UPDATE dormitories d
            SET d.total_rooms = (SELECT COUNT(*) FROM rooms r WHERE r.dormitory_id = d.id),
                d.capacity = (SELECT COALESCE(SUM(r.capacity), 0) FROM rooms r WHERE r.dormitory_id = d.id)
          WHERE d.id = ?',
        [$dormitoryId]
    );
}

function notify_user(int $userId, string $type, string $title, string $message, ?string $link = null): void
{
    try {
        db()->insert(
            'INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)',
            [$userId, $type, $title, $message, $link]
        );
    } catch (Throwable $e) {
        // A missing notification must never break the business operation.
        error_log('notify_user failed: ' . $e->getMessage());
    }
}

function audit_log(string $action, ?string $entity = null, ?int $entityId = null, array $meta = []): void
{
    try {
        $user = auth_user();

        db()->insert(
            'INSERT INTO audit_log (user_id, action, entity, entity_id, meta, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $user['id'] ?? null,
                $action,
                $entity,
                $entityId,
                $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_SLASHES),
                client_ip(),
            ]
        );
    } catch (Throwable $e) {
        error_log('audit_log failed: ' . $e->getMessage());
    }
}

/**
 * Recalculate a room's occupancy from its active bookings. Idempotent, so it
 * repairs drift caused by manual database edits as well as normal use.
 */
function sync_room(int $roomId): void
{
    db()->exec(
        "UPDATE rooms r
            SET r.current_occupancy = (
                    SELECT COUNT(*) FROM room_bookings b
                     WHERE b.room_id = r.id AND b.status IN ('pending', 'confirmed')
                ),
                r.is_available = (
                    SELECT COUNT(*) FROM room_bookings b
                     WHERE b.room_id = r.id AND b.status IN ('pending', 'confirmed')
                ) < r.capacity
          WHERE r.id = ?",
        [$roomId]
    );
}

function normalise_registration_input(array $data): array
{
    $data = normalize_keys($data, [
        'firstName'          => 'first_name',
        'lastName'           => 'last_name',
        'dob'                => 'date_of_birth',
        'dateOfBirth'        => 'date_of_birth',
        'emergencyContact'   => 'emergency_contact',
        'needAccommodation'  => 'need_accommodation',
        'dormId'             => 'dormitory',
        'dormitoryCode'      => 'dormitory',
    ]);

    if (array_key_exists('need_accommodation', $data) && !is_bool($data['need_accommodation'])) {
        $data['need_accommodation'] = in_array(
            strtolower((string) $data['need_accommodation']),
            ['1', 'yes', 'true', 'on'],
            true
        );
    }

    if (isset($data['semester']) && is_string($data['semester']) && ctype_digit($data['semester'])) {
        $data['semester'] = (int) $data['semester'];
    }

    return $data;
}

/**
 * Create a student record, login account, registration and optional room
 * booking as one atomic operation.
 *
 * @return array{student_id:int, student_number:string, registration_id:int, booking:?array}
 */
function register_student(array $input, bool $createAccount = true): array
{
    $data = validate(normalise_registration_input($input), [
        'first_name'          => 'required|string|max:100',
        'last_name'           => 'required|string|max:100',
        'email'               => 'required|email|max:150',
        'phone'               => 'required|string|max:20',
        'date_of_birth'       => 'required|date|past',
        'gender'              => 'required|in:male,female,other',
        'address'             => 'nullable|string|max:500',
        'emergency_contact'   => 'nullable|string|max:200',
        'department'          => 'required|string|max:20',
        'program'             => 'required|string|max:50',
        'level'               => 'required|in:undergraduate,graduate,postgraduate',
        'semester'            => 'required|integer|min:1|max:4',
        'password'            => $createAccount ? 'required|string|min:8|max:72' : 'nullable|string|max:72',
        'need_accommodation'  => 'nullable|bool',
        'dormitory'           => 'nullable|string|max:20',
    ]);

    return db()->transaction(function (Database $db) use ($data, $createAccount): array {
        $email = strtolower((string) $data['email']);

        $existingUser = $db->one('SELECT id FROM users WHERE email = ?', [$email]);
        if ($existingUser !== null) {
            throw new HttpException('An account already exists for this email address. Please sign in instead.', 409);
        }

        $department = find_department((string) $data['department']);
        $program = find_program((string) $data['program'], (int) $department['id']);

        $student = $db->one('SELECT * FROM students WHERE email = ?', [$email]);

        if ($student !== null) {
            $linked = $db->one('SELECT id FROM users WHERE student_record_id = ?', [(int) $student['id']]);
            if ($linked !== null) {
                throw new HttpException('This student already has an account. Please sign in instead.', 409);
            }

            $db->exec(
                'UPDATE students
                    SET first_name = ?, last_name = ?, phone = ?, date_of_birth = ?, gender = ?,
                        address = ?, emergency_contact = ?
                  WHERE id = ?',
                [
                    $data['first_name'],
                    $data['last_name'],
                    $data['phone'],
                    $data['date_of_birth'],
                    $data['gender'],
                    $data['address'],
                    $data['emergency_contact'],
                    (int) $student['id'],
                ]
            );
            $studentId = (int) $student['id'];
        } else {
            $studentId = $db->insert(
                'INSERT INTO students (first_name, last_name, email, phone, date_of_birth, gender, address, emergency_contact)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $data['first_name'],
                    $data['last_name'],
                    $email,
                    $data['phone'],
                    $data['date_of_birth'],
                    $data['gender'],
                    $data['address'],
                    $data['emergency_contact'],
                ]
            );
        }

        $studentNumber = (string) $db->value('SELECT student_number FROM students WHERE id = ?', [$studentId], '');
        if ($studentNumber === '') {
            $studentNumber = sprintf('MTU/%s/%04d', substr(academic_year(), 0, 4), $studentId);
            $db->exec('UPDATE students SET student_number = ? WHERE id = ?', [$studentNumber, $studentId]);
        }

        $duplicate = $db->one(
            'SELECT id FROM student_registrations
              WHERE student_id = ? AND academic_year = ? AND semester = ?',
            [$studentId, academic_year(), (int) $data['semester']]
        );

        if ($duplicate !== null) {
            throw new HttpException('A registration for this academic year and semester already exists.', 409);
        }

        $registrationId = $db->insert(
            'INSERT INTO student_registrations (student_id, department_id, program_id, level, semester, academic_year)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $studentId,
                (int) $department['id'],
                (int) $program['id'],
                $data['level'],
                (int) $data['semester'],
                academic_year(),
            ]
        );

        if ($createAccount) {
            $userId = $db->insert(
                'INSERT INTO users (student_id, email, password_hash, first_name, last_name, role, student_record_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $studentNumber,
                    $email,
                    password_hash((string) $data['password'], PASSWORD_DEFAULT),
                    $data['first_name'],
                    $data['last_name'],
                    ROLE_STUDENT,
                    $studentId,
                ]
            );

            notify_user(
                $userId,
                'account',
                'Welcome to MTU-SIMS',
                'Your student account is ready. Your registration is pending approval.',
                'registrations'
            );
        }

        $booking = null;
        if (!empty($data['need_accommodation']) && !empty($data['dormitory'])) {
            $booking = book_room($studentId, (string) $data['dormitory'], (int) $data['semester'], $db);
        }

        audit_log('student.register', 'students', $studentId, ['program' => $program['code']]);

        return [
            'student_id'      => $studentId,
            'student_number'  => $studentNumber,
            'registration_id' => $registrationId,
            'booking'         => $booking,
        ];
    });
}

/**
 * Book the first available room in a dormitory.
 *
 * Expects to run inside an open transaction (register_student passes its own
 * connection); the room row is locked so two concurrent bookings cannot claim
 * the same last bed.
 *
 * @return array{booking_id:int, reference:string, room_number:string, dormitory:string}
 */
function book_room(int $studentRecordId, string $dormitoryValue, int|string|null $semester = null, ?Database $connection = null): array
{
    $db = $connection ?? db();
    $semesterValue = semester_label($semester);

    $student = $db->one('SELECT * FROM students WHERE id = ?', [$studentRecordId]);
    if ($student === null) {
        throw new HttpException('Student record not found.', 404);
    }

    $dormitory = find_dormitory($dormitoryValue);

    if ($dormitory['type'] !== 'mixed' && $dormitory['type'] !== $student['gender']) {
        throw new HttpException(
            sprintf('%s is a %s residence and cannot accommodate this student.', $dormitory['name'], $dormitory['type']),
            422
        );
    }

    $existing = $db->one(
        "SELECT id, booking_reference FROM room_bookings
          WHERE student_id = ? AND semester = ? AND status IN ('pending', 'confirmed')",
        [$studentRecordId, $semesterValue]
    );

    if ($existing !== null) {
        throw new HttpException(
            'You already have a room booking for this semester (' . $existing['booking_reference'] . ').',
            409
        );
    }

    $room = $db->one(
        'SELECT id, room_number, capacity, current_occupancy
           FROM rooms
          WHERE dormitory_id = ? AND is_available = TRUE AND current_occupancy < capacity
          ORDER BY room_number
          LIMIT 1
          FOR UPDATE',
        [(int) $dormitory['id']]
    );

    if ($room === null) {
        throw new HttpException('No rooms are currently available in ' . $dormitory['name'] . '.', 409);
    }

    $reference = generate_booking_reference((string) $dormitory['code']);

    $bookingId = $db->insert(
        'INSERT INTO room_bookings (student_id, room_id, dormitory_id, semester, booking_reference)
         VALUES (?, ?, ?, ?, ?)',
        [$studentRecordId, (int) $room['id'], (int) $dormitory['id'], $semesterValue, $reference]
    );

    sync_room((int) $room['id']);

    $account = $db->one('SELECT id FROM users WHERE student_record_id = ?', [$studentRecordId]);
    if ($account !== null) {
        notify_user(
            (int) $account['id'],
            'booking',
            'Room booking received',
            sprintf(
                'Room %s in %s is reserved for %s. Reference %s.',
                $room['room_number'],
                $dormitory['name'],
                $semesterValue,
                $reference
            ),
            'bookings'
        );
    }

    return [
        'booking_id'  => $bookingId,
        'reference'   => $reference,
        'room_number' => $room['room_number'],
        'dormitory'   => $dormitory['name'],
        'semester'    => $semesterValue,
        'status'      => 'pending',
    ];
}

/**
 * Cancel a booking and release the bed. Staff may cancel any booking, students
 * only their own.
 */
function cancel_booking(int $bookingId, ?int $studentRecordId = null, bool $asStaff = false): array
{
    return db()->transaction(function (Database $db) use ($bookingId, $studentRecordId, $asStaff): array {
        $booking = $db->one(
            'SELECT b.*, r.room_number, d.name AS dormitory_name
               FROM room_bookings b
               JOIN rooms r ON r.id = b.room_id
               JOIN dormitories d ON d.id = b.dormitory_id
              WHERE b.id = ?
              FOR UPDATE',
            [$bookingId]
        );

        if ($booking === null) {
            throw new HttpException('Booking not found.', 404);
        }

        if (!$asStaff && (int) $booking['student_id'] !== (int) $studentRecordId) {
            throw new HttpException('You can only cancel your own bookings.', 403);
        }

        if ($booking['status'] === 'cancelled') {
            throw new HttpException('This booking has already been cancelled.', 409);
        }

        $db->exec("UPDATE room_bookings SET status = 'cancelled' WHERE id = ?", [$bookingId]);
        sync_room((int) $booking['room_id']);

        $account = $db->one('SELECT id FROM users WHERE student_record_id = ?', [(int) $booking['student_id']]);
        if ($account !== null) {
            notify_user(
                (int) $account['id'],
                'booking',
                'Room booking cancelled',
                sprintf('Booking %s for room %s has been cancelled.', $booking['booking_reference'], $booking['room_number']),
                'bookings'
            );
        }

        audit_log('booking.cancel', 'room_bookings', $bookingId, ['reference' => $booking['booking_reference']]);

        return [
            'booking_id' => $bookingId,
            'reference'  => $booking['booking_reference'],
            'status'     => 'cancelled',
        ];
    });
}

function set_registration_status(int $registrationId, string $status, ?string $note = null): array
{
    if (!in_array($status, ['approved', 'rejected', 'pending'], true)) {
        throw new HttpException('Unknown registration status.', 422);
    }

    return db()->transaction(function (Database $db) use ($registrationId, $status, $note): array {
        $registration = $db->one(
            'SELECT id, student_id, academic_year, semester FROM student_registrations WHERE id = ?',
            [$registrationId]
        );

        if ($registration === null) {
            throw new HttpException('Registration not found.', 404);
        }

        $admin = auth_user();
        $db->exec(
            'UPDATE student_registrations
                SET status = ?, note = ?, reviewed_by = ?, reviewed_at = NOW()
              WHERE id = ?',
            [$status, $note, $admin['id'] ?? null, $registrationId]
        );

        // The student's overall record mirrors their latest registration state.
        $db->exec('UPDATE students SET status = ? WHERE id = ?', [$status, (int) $registration['student_id']]);

        $account = $db->one('SELECT id FROM users WHERE student_record_id = ?', [(int) $registration['student_id']]);
        if ($account !== null) {
            notify_user(
                (int) $account['id'],
                'registration',
                'Registration ' . $status,
                sprintf(
                    'Your registration for %s semester %s has been %s.%s',
                    $registration['academic_year'],
                    $registration['semester'],
                    $status,
                    $note ? ' Note: ' . $note : ''
                ),
                'registrations'
            );
        }

        audit_log('registration.' . $status, 'student_registrations', $registrationId);

        return ['registration_id' => $registrationId, 'status' => $status];
    });
}

/* -------------------------------------------------------------------------
 * EduConnect portal services
 * ---------------------------------------------------------------------- */

/**
 * Course ids a portal user is allowed to see. Students only see courses they
 * are enrolled in; instructors see courses they teach; admins see everything.
 */
function portal_course_ids(array $user, bool $activeOnly = true): array
{
    $db = portal_db();
    $role = $user['role'] ?? ROLE_STUDENT;

    if ($role === 'admin') {
        $sql = 'SELECT id FROM courses' . ($activeOnly ? ' WHERE is_active = 1' : '');
        return array_map('intval', array_column($db->all($sql), 'id'));
    }

    $clause = $activeOnly ? ' AND c.is_active = 1' : '';

    if ($role === 'instructor') {
        $rows = $db->all(
            'SELECT c.id FROM courses c WHERE c.instructor_id = ?' . $clause,
            [(int) $user['id']]
        );
    } else {
        $rows = $db->all(
            'SELECT e.course_id AS id
               FROM enrollments e
               JOIN courses c ON c.id = e.course_id
              WHERE e.student_id = ? AND e.status <> \'dropped\'' . $clause,
            [(int) $user['id']]
        );
    }

    return array_map('intval', array_column($rows, 'id'));
}

/**
 * Verify a course exists and the caller may read it, then return the row.
 */
function portal_require_course(array $user, int $courseId): array
{
    $course = portal_db()->one('SELECT * FROM courses WHERE id = ?', [$courseId]);

    if ($course === null) {
        throw new HttpException('Course not found.', 404);
    }

    if ($user['role'] !== 'admin' && !in_array($courseId, portal_course_ids($user, false), true)) {
        throw new HttpException('You are not enrolled in that course.', 403);
    }

    return $course;
}

/**
 * Ugandan 4.0 GPA scale used by MTU.
 */
function portal_grade_point(float $score): float
{
    return match (true) {
        $score >= 80 => 4.0,
        $score >= 75 => 3.5,
        $score >= 70 => 3.0,
        $score >= 65 => 2.5,
        $score >= 60 => 2.0,
        $score >= 55 => 1.5,
        $score >= 50 => 1.0,
        default      => 0.0,
    };
}

function portal_letter_grade(float $score): string
{
    return match (true) {
        $score >= 80 => 'A',
        $score >= 75 => 'B+',
        $score >= 70 => 'B',
        $score >= 65 => 'C+',
        $score >= 60 => 'C',
        $score >= 55 => 'D+',
        $score >= 50 => 'D',
        default      => 'F',
    };
}

function portal_gpa(int $portalUserId): array
{
    $rows = portal_db()->all(
        'SELECT e.current_grade, c.credits
           FROM enrollments e
           JOIN courses c ON c.id = e.course_id
          WHERE e.student_id = ? AND e.current_grade IS NOT NULL',
        [$portalUserId]
    );

    if ($rows === []) {
        return ['gpa' => null, 'credits' => 0, 'graded' => 0];
    }

    $points = 0.0;
    $credits = 0;

    foreach ($rows as $row) {
        $points += portal_grade_point((float) $row['current_grade']) * (int) $row['credits'];
        $credits += (int) $row['credits'];
    }

    return [
        'gpa'     => $credits > 0 ? round($points / $credits, 2) : null,
        'credits' => $credits,
        'graded'  => count($rows),
    ];
}

function portal_notify(int $portalUserId, string $type, string $title, ?string $message = null, ?string $link = null): void
{
    portal_db()->insert(
        'INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)',
        [$portalUserId, $type, $title, $message, $link]
    );
}

/**
 * Accept "2026-10-30", "2026-10-30 14:00" and "2026-10-30T14:00" and return a
 * MySQL DATETIME (or null). Keeps the API friendly to <input type="datetime-local">.
 */
function portal_datetime(?string $value): ?string
{
    if ($value === null || trim($value) === '') {
        return null;
    }

    $value = str_replace('T', ' ', trim($value));
    $timestamp = strtotime($value);

    return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
}
