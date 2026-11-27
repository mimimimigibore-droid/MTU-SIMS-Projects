<?php
declare(strict_types=1);

/**
 * Entry point for every JSON endpoint. Loads the shared libraries, normalises
 * request/response handling and turns any exception into a JSON error instead
 * of an HTML stack trace.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/services.php';

send_cors_headers();
handle_preflight();
start_app_session();

set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof ValidationException) {
        json_response([
            'success' => false,
            'message' => $e->getMessage(),
            'errors'  => $e->errors,
        ], 422);
    }

    if ($e instanceof HttpException) {
        json_response(array_merge([
            'success' => false,
            'message' => $e->getMessage(),
        ], $e->extra), $e->status);
    }

    error_log(sprintf('[%s] %s in %s:%d', APP_NAME, $e->getMessage(), $e->getFile(), $e->getLine()));

    json_response([
        'success' => false,
        'message' => APP_DEBUG ? $e->getMessage() : 'An unexpected server error occurred.',
    ], 500);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();

    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }

    echo json_encode([
        'success' => false,
        'message' => APP_DEBUG ? $error['message'] : 'An unexpected server error occurred.',
    ]);
});

csrf_validate();

// Legacy compatibility: older endpoints reference the global $db instance.
$db = db();
