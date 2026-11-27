<?php
declare(strict_types=1);

/**
 * POST api/registration.php
 *
 * Public student registration. Creates the student record, the login account,
 * the academic registration and an optional room booking in one transaction.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('POST');

$payload = request_data();

if (array_key_exists('terms', $payload) && !filter_var($payload['terms'], FILTER_VALIDATE_BOOLEAN)) {
    fail('You must accept the terms and conditions to register.', 422);
}

$result = register_student($payload, true);

ok([
    'student_id'      => $result['student_id'],
    'student_number'  => $result['student_number'],
    'registration_id' => $result['registration_id'],
    'booking'         => $result['booking'],
], 'Registration submitted. Your account is ready — you can sign in now.', 201);
