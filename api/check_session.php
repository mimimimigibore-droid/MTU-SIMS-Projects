<?php
declare(strict_types=1);

/**
 * GET  api/check_session.php  — who am I?
 * Also hands the page its CSRF token.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('GET');

$user = auth_user();

if ($user === null) {
    json_response([
        'success'      => true,
        'is_logged_in' => false,
        'user'         => null,
    ]);
}

json_response([
    'success'      => true,
    'is_logged_in' => true,
    'user'         => sims_user_payload($user, csrf_token()),
]);
