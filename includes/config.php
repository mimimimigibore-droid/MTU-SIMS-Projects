<?php
declare(strict_types=1);

/**
 * Central configuration for MTU-SIMS.
 *
 * Machine-specific values belong in config/local.php, which must return an
 * array using the same keys as $defaults below. Environment variables take
 * precedence over the defaults, local.php takes precedence over both.
 */

$defaults = [
    'app_name'            => 'MTU-SIMS',
    'app_debug'           => true,
    'timezone'            => 'Africa/Kampala',
    'db_host'             => '127.0.0.1',
    'db_port'             => 3306,
    'db_user'             => 'root',
    'db_pass'             => '',
    'db_name'             => 'mtu_sims',
    'portal_db_name'      => 'edu_portal',
    'session_name'        => 'MTUSIMS',
    'csrf_enforce'        => true,
    'max_login_attempts'  => 5,
    'lockout_minutes'     => 15,
];

$envMap = [
    'db_host'        => 'MTU_DB_HOST',
    'db_port'        => 'MTU_DB_PORT',
    'db_user'        => 'MTU_DB_USER',
    'db_pass'        => 'MTU_DB_PASS',
    'db_name'        => 'MTU_DB_NAME',
    'portal_db_name' => 'MTU_PORTAL_DB_NAME',
    'app_debug'      => 'MTU_APP_DEBUG',
];

foreach ($envMap as $key => $variable) {
    $value = getenv($variable);
    if ($value !== false && $value !== '') {
        $defaults[$key] = $value;
    }
}

$defaults['db_port'] = (int) $defaults['db_port'];
$defaults['max_login_attempts'] = (int) $defaults['max_login_attempts'];
$defaults['lockout_minutes'] = (int) $defaults['lockout_minutes'];
$defaults['app_debug'] = filter_var($defaults['app_debug'], FILTER_VALIDATE_BOOLEAN);
$defaults['csrf_enforce'] = filter_var($defaults['csrf_enforce'], FILTER_VALIDATE_BOOLEAN);

$localFile = dirname(__DIR__) . '/config/local.php';
if (is_file($localFile)) {
    $local = require $localFile;
    if (is_array($local)) {
        $defaults = array_merge($defaults, $local);
    }
}

$constants = [
    'APP_NAME'            => 'app_name',
    'APP_DEBUG'           => 'app_debug',
    'APP_TIMEZONE'        => 'timezone',
    'DB_HOST'             => 'db_host',
    'DB_PORT'             => 'db_port',
    'DB_USER'             => 'db_user',
    'DB_PASS'             => 'db_pass',
    'DB_NAME'             => 'db_name',
    'PORTAL_DB_NAME'      => 'portal_db_name',
    'SESSION_NAME'        => 'session_name',
    'CSRF_ENFORCE'        => 'csrf_enforce',
    'MAX_LOGIN_ATTEMPTS'  => 'max_login_attempts',
    'LOCKOUT_MINUTES'     => 'lockout_minutes',
    'APP_ROOT'            => null,
    'UPLOADS_PATH'        => null,
];

foreach ($constants as $constant => $key) {
    if (defined($constant)) {
        continue;
    }
    if ($constant === 'APP_ROOT') {
        define($constant, dirname(__DIR__));
    } elseif ($constant === 'UPLOADS_PATH') {
        define($constant, dirname(__DIR__) . '/uploads');
    } else {
        define($constant, $defaults[$key]);
    }
}

date_default_timezone_set(APP_TIMEZONE);
