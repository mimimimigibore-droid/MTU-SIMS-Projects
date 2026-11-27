<?php
declare(strict_types=1);

/**
 * GET   api/profile.php  — current profile
 * PATCH api/profile.php  — update visible details
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET', 'PATCH', 'POST');

$user = require_auth();

if (request_method() === 'GET') {
    $student = null;
    if (!empty($user['student_record_id'])) {
        $student = db()->one(
            'SELECT id, student_number, first_name, last_name, email, phone, date_of_birth, gender,
                    address, emergency_contact, status, registration_date
               FROM students WHERE id = ?',
            [(int) $user['student_record_id']]
        );
    }

    ok([
        'account' => sims_user_payload($user),
        'student' => $student,
    ]);
}

$data = validate(request_data(), [
    'first_name'        => 'nullable|string|max:100',
    'last_name'         => 'nullable|string|max:100',
    'phone'             => 'nullable|string|max:20',
    'date_of_birth'     => 'nullable|date|past',
    'gender'            => 'nullable|in:male,female,other',
    'address'           => 'nullable|string|max:500',
    'emergency_contact' => 'nullable|string|max:200',
]);

if (array_filter($data, static fn ($value): bool => $value !== null) === []) {
    fail('Nothing to update.', 422);
}

db()->transaction(static function (Database $db) use ($user, $data): void {
    $accountFields = [];
    $accountParams = [];

    foreach (['first_name', 'last_name', 'phone'] as $field) {
        if ($data[$field] !== null) {
            $accountFields[] = "{$field} = ?";
            $accountParams[] = $data[$field];
        }
    }

    if ($accountFields !== []) {
        $accountParams[] = (int) $user['id'];
        $db->exec('UPDATE users SET ' . implode(', ', $accountFields) . ' WHERE id = ?', $accountParams);
    }

    if (!empty($user['student_record_id'])) {
        $studentFields = [];
        $studentParams = [];

        foreach (['first_name', 'last_name', 'phone', 'date_of_birth', 'gender', 'address', 'emergency_contact'] as $field) {
            if ($data[$field] !== null) {
                $studentFields[] = "{$field} = ?";
                $studentParams[] = $data[$field];
            }
        }

        if ($studentFields !== []) {
            $studentParams[] = (int) $user['student_record_id'];
            $db->exec('UPDATE students SET ' . implode(', ', $studentFields) . ' WHERE id = ?', $studentParams);
        }
    }
});

audit_log('profile.update', 'users', (int) $user['id']);

ok(null, 'Profile updated.');
