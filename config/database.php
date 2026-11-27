<?php
declare(strict_types=1);

/**
 * Legacy entry point kept so existing `require config/database.php` calls keep
 * working. New code should require includes/bootstrap.php instead, which also
 * sets up sessions, error handling and the helper libraries.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';

$db = db();
