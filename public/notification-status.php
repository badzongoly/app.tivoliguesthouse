<?php
declare(strict_types=1);

use Tivoli\Security\PermissionDenied;
use Tivoli\Service\ReminderService;

require_once dirname(__DIR__).'/bootstrap/security.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$testing = getenv('TIVOLI_TEST_MODE') === '1';
if ($testing) header('X-Tivoli-Test-Mode: synthetic');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Unsupported delivery receipt.');
}
try {
    $synthetic = $testing && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true);
    if (!$synthetic && !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['1','on'], true)) {
        throw new PermissionDenied('Secure transport required.');
    }
    $config = access_config();
    if ($method === 'GET') {
        $token = $config['notifications']['whatsapp']['verify_token'] ?? null;
        if (!is_string($token) || trim($token) === '' || ($_GET['hub_mode'] ?? '') !== 'subscribe'
            || !is_string($_GET['hub_verify_token'] ?? null) || !hash_equals($token, $_GET['hub_verify_token'])
            || !is_string($_GET['hub_challenge'] ?? null)
            || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $_GET['hub_challenge'])) {
            throw new PermissionDenied('Invalid verification request.');
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $_GET['hub_challenge'];
        exit;
    }
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json') throw new InvalidArgumentException('Expected JSON.');
    $body = file_get_contents('php://input', false, null, 0, 100001);
    if (!is_string($body)) throw new InvalidArgumentException('Missing body.');
    $signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
    // Authenticate before access_service() creates a database connection. The service rechecks its inputs.
    ReminderService::verifyReceiptSignature($body, $signature, $config);
    (new ReminderService(access_service(), null, $config))->receiveStatus($body, $signature);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"received":true}';
} catch (Throwable $e) {
    http_response_code($e instanceof PermissionDenied ? 403 : ($e instanceof PDOException ? 503 : 400));
    echo 'Delivery receipt unavailable.';
}
