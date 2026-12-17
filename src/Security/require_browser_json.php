<?php
declare(strict_types=1);

// Embedded staff requests only. Older clients still need a valid session and CSRF on writes.
if (getenv('TIVOLI_TEST_MODE') === '1') header('X-Tivoli-Test-Mode: synthetic');
header('Cross-Origin-Resource-Policy: same-origin');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"error":"Access denied."}');
}
