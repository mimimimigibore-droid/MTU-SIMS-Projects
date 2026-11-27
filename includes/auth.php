<?php
declare(strict_types=1);

/**
 * Session handling, authentication and role checks for both portals.
 *
 * MTU-SIMS users live in the `users` table of the mtu_sims database.
 * EduConnect users live in `portal_users` of the edu_portal database and get a
 * separate session key so the two portals can be signed in independently.
 */

const ROLE_STUDENT = 'student';
const ROLE_ADMIN = 'admin';
const ROLE_STAFF = 'staff';

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/* -------------------------------------------------------------------------
 * MTU-SIMS users
 * ---------------------------------------------------------------------- */

function auth_user(): ?array
{
    static $cached = false;

    if ($cached !== false) {
        return $cached;
    }

    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return $cached = null;
    }

    $user = db()->one(
        'SELECT u.id, u.email, u.first_name, u.last_name, u.role, u.is_active,
                u.student_id, u.student_record_id, u.last_login,
                s.student_number, s.status AS student_status, s.gender, s.phone
           FROM users u
           LEFT JOIN students s ON s.id = u.student_record_id
          WHERE u.id = ?',
        [(int) $id]
    );

    if ($user === null || !(int) $user['is_active']) {
        $_SESSION = [];
        return $cached = null;
    }

    return $cached = $user;
}

function auth_check(): bool
{
    return auth_user() !== null;
}

function require_auth(array $roles = []): array
{
    $user = auth_user();

    if ($user === null) {
        throw new HttpException('You need to sign in to continue.', 401);
    }

    if ($roles !== [] && !in_array($user['role'], $roles, true)) {
        throw new HttpException('You do not have permission to perform this action.', 403);
    }

    return $user;
}

function require_staff(): array
{
    return require_auth([ROLE_ADMIN, ROLE_STAFF]);
}

function require_admin(): array
{
    return require_auth([ROLE_ADMIN]);
}

function login_user(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['first_name'] = $user['first_name'];
    $_SESSION['last_name'] = $user['last_name'];
    $_SESSION['is_logged_in'] = true;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();
}

function sims_user_payload(array $user, ?string $csrf = null): array
{
    $payload = [
        'id'                => (int) $user['id'],
        'student_id'        => $user['student_id'] ?? $user['student_number'] ?? null,
        'student_record_id' => isset($user['student_record_id']) ? (int) $user['student_record_id'] : null,
        'email'             => $user['email'],
        'first_name'        => $user['first_name'],
        'last_name'         => $user['last_name'],
        'full_name'         => trim($user['first_name'] . ' ' . $user['last_name']),
        'role'              => $user['role'],
        'status'            => $user['student_status'] ?? null,
    ];

    if ($csrf !== null) {
        $payload['csrf_token'] = $csrf;
    }

    return $payload;
}

/* -------------------------------------------------------------------------
 * Login throttling
 * ---------------------------------------------------------------------- */

function login_is_locked(array $user): bool
{
    if (empty($user['locked_until'])) {
        return false;
    }

    return strtotime((string) $user['locked_until']) > time();
}

function record_failed_login(int $userId): void
{
    $db = db();
    $db->exec('UPDATE users SET failed_attempts = failed_attempts + 1 WHERE id = ?', [$userId]);

    $attempts = (int) $db->value('SELECT failed_attempts FROM users WHERE id = ?', [$userId], 0);
    if ($attempts >= MAX_LOGIN_ATTEMPTS) {
        $db->exec(
            'UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
            [LOCKOUT_MINUTES, $userId]
        );
    }
}

function clear_login_attempts(int $userId): void
{
    db()->exec('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$userId]);
}

/* -------------------------------------------------------------------------
 * EduConnect users
 * ---------------------------------------------------------------------- */

function portal_user(): ?array
{
    static $cached = false;

    if ($cached !== false) {
        return $cached;
    }

    $id = $_SESSION['portal_user_id'] ?? null;
    if (!$id) {
        return $cached = null;
    }

    $user = portal_db()->one(
        'SELECT id, student_id, email, first_name, last_name, role, department, avatar_url, is_active
           FROM portal_users WHERE id = ?',
        [(int) $id]
    );

    if ($user === null || !(int) $user['is_active']) {
        unset($_SESSION['portal_user_id']);
        return $cached = null;
    }

    return $cached = $user;
}

function require_portal_auth(array $roles = []): array
{
    $user = portal_user();

    if ($user === null) {
        throw new HttpException('You need to sign in to the EduConnect portal.', 401);
    }

    if ($roles !== [] && !in_array($user['role'], $roles, true)) {
        throw new HttpException('You do not have permission to perform this action.', 403);
    }

    return $user;
}

function portal_login_user(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['portal_user_id'] = (int) $user['id'];
    $_SESSION['portal_role'] = $user['role'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function portal_logout_user(): void
{
    unset($_SESSION['portal_user_id'], $_SESSION['portal_role']);
}

function portal_user_payload(array $user, ?string $csrf = null): array
{
    $payload = [
        'id'         => (int) $user['id'],
        'student_id' => $user['student_id'],
        'email'      => $user['email'],
        'first_name' => $user['first_name'],
        'last_name'  => $user['last_name'],
        'full_name'  => trim($user['first_name'] . ' ' . $user['last_name']),
        'role'       => $user['role'],
        'department' => $user['department'],
        'avatar_url' => $user['avatar_url'],
    ];

    if ($csrf !== null) {
        $payload['csrf_token'] = $csrf;
    }

    return $payload;
}

function portal_login_is_locked(array $user): bool
{
    if (empty($user['locked_until'])) {
        return false;
    }

    return strtotime((string) $user['locked_until']) > time();
}

function record_failed_portal_login(int $userId): void
{
    $db = portal_db();
    $db->exec('UPDATE portal_users SET failed_attempts = failed_attempts + 1 WHERE id = ?', [$userId]);

    $attempts = (int) $db->value('SELECT failed_attempts FROM portal_users WHERE id = ?', [$userId], 0);
    if ($attempts >= MAX_LOGIN_ATTEMPTS) {
        $db->exec(
            'UPDATE portal_users SET locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
            [LOCKOUT_MINUTES, $userId]
        );
    }
}

function clear_portal_login_attempts(int $userId): void
{
    portal_db()->exec('UPDATE portal_users SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$userId]);
}

/* -------------------------------------------------------------------------
 * CSRF
 * ---------------------------------------------------------------------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * State-changing requests from an authenticated browser session must carry the
 * token. Anonymous endpoints (login, public registration) are exempt because
 * there is no session authority to abuse.
 */
function csrf_validate(bool $force = false): void
{
    if (!CSRF_ENFORCE) {
        return;
    }

    if (in_array(request_method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    if (!$force && !auth_check() && !portal_user()) {
        return;
    }

    $token = request_header('X-CSRF-Token') ?? (string) input('_csrf', '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');

    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        throw new HttpException('Your session has expired. Refresh the page and try again.', 419);
    }
}
