<?php
declare(strict_types=1);

/**
 * HTTP plumbing shared by every JSON endpoint: responses, input parsing and
 * CORS. Endpoints stay readable because all of this lives in one place.
 */

final class HttpException extends RuntimeException
{
    public int $status;
    public array $extra;

    public function __construct(string $message, int $status = 400, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->extra = $extra;
    }
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    return ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/**
 * Same-origin only. When the caller's Origin matches the current host we echo
 * it back (and allow credentials); anything else gets no CORS headers at all.
 */
function send_cors_headers(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return;
    }

    $host = $_SERVER['HTTP_HOST'] ?? '';
    $expected = (is_https() ? 'https://' : 'http://') . $host;

    if (strcasecmp($origin, $expected) !== 0) {
        return;
    }

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

function handle_preflight(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'OPTIONS') {
        return;
    }

    header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Requested-With');
    header('Access-Control-Max-Age: 86400');
    http_response_code(204);
    exit;
}

function json_response(array $payload, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ok(mixed $data = null, ?string $message = null, int $status = 200): void
{
    $payload = ['success' => true];

    if ($message !== null) {
        $payload['message'] = $message;
    }

    if ($data !== null) {
        $payload['data'] = $data;
    }

    json_response($payload, $status);
}

function fail(string $message, int $status = 400, array $extra = []): void
{
    json_response(array_merge(['success' => false, 'message' => $message], $extra), $status);
}

function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/**
 * Merge JSON and form bodies into one array so endpoints do not care how the
 * client encoded the request.
 */
function request_data(): array
{
    static $data = null;

    if ($data !== null) {
        return $data;
    }

    $data = $_POST;
    $raw = file_get_contents('php://input');

    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = array_merge($data, $decoded);
        } elseif (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded')) {
            parse_str($raw, $parsed);
            if (is_array($parsed)) {
                $data = array_merge($data, $parsed);
            }
        }
    }

    return $data;
}

function input(string $key, mixed $default = null): mixed
{
    return request_data()[$key] ?? $default;
}

function input_bool(string $key, bool $default = false): bool
{
    $value = input($key, $default);

    if (is_bool($value)) {
        return $value;
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
}

function query(string $key, mixed $default = null): mixed
{
    return $_GET[$key] ?? $default;
}

function request_header(string $name): ?string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

    return $_SERVER[$key] ?? $_SERVER[str_replace('HTTP_', '', $key)] ?? null;
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function require_method(string ...$allowed): void
{
    $method = request_method();

    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        throw new HttpException('Method not allowed. Expected ' . implode(' or ', $allowed) . '.', 405);
    }
}
