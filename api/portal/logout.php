<?php
declare(strict_types=1);

/**
 * POST api/portal/logout.php — end the EduConnect session only.
 */

require_once dirname(dirname(__DIR__)) . '/includes/bootstrap.php';

require_method('POST');

portal_logout_user();

ok(null, 'You have been signed out of EduConnect.');
