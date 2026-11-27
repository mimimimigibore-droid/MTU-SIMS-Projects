<?php
declare(strict_types=1);

/**
 * POST api/logout.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

require_method('POST');

if (auth_check()) {
    audit_log('auth.logout', 'users', (int) auth_user()['id']);
}

logout_user();

ok(null, 'You have been signed out.');
