<?php
declare(strict_types=1);

use Tivoli\Security\PermissionDenied;
use Tivoli\Service\OpenClawAccess;

// Only reached through the authenticated hr-settings.php entry point.
ini_set('display_errors', '0');
header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Use the OpenClaw settings form.');
}

$actor = (int)$user['id'];
$section = 'openclaw';
$layoutPage = 'hr';
$layoutTitle = 'OpenClaw';
$error = '';
$notice = $_SESSION['openclaw_notice'] ?? '';
unset($_SESSION['openclaw_notice']);

try {
    $access = new OpenClawAccess(access_service());
    if ($method === 'POST') {
        access_check_csrf();
        if (headers_sent()) {
            throw new RuntimeException('Cannot deliver a key safely.');
        }
        try {
            $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
            $key = $access->change(
                $actor,
                (int)$user['session_version'],
                $action,
                is_string($_POST['operation_key'] ?? null) ? $_POST['operation_key'] : '',
                is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : ''
            );
            if ($action === 'revoke' && $key === null) {
                $_SESSION['openclaw_notice'] = 'Access revoked. OpenClaw can no longer read the Daily Summary.';
                header('Location: hr-settings.php?section=openclaw', true, 303);
                exit;
            }
            if (!is_string($key) || !in_array($action, ['issue', 'rotate'], true)) {
                throw new RuntimeException('Unexpected key operation.');
            }

            // Deliver the secret once, without putting it in the page, session or URL.
            header('Content-Type: text/plain; charset=UTF-8');
            header('Content-Disposition: attachment; filename="tivoli-openclaw.key"');
            header('Content-Security-Policy: sandbox');
            header('X-Content-Type-Options: nosniff');
            echo $key, "\n";
            exit;
        } catch (InvalidArgumentException $invalid) {
            access_service()->audit($actor,'openclaw.settings','integration','daily_summary','denied');
            http_response_code(400);
            $error = $invalid->getMessage();
        }
    }
    $keyStatus = $access->status($actor);
} catch (PermissionDenied $denied) {
    http_response_code(403);
    exit('OpenClaw settings require an authorized administrator and a secure connection.');
} catch (Throwable $failure) {
    if (http_response_code() === 403) {
        exit('This form expired. Reload the page and try again.');
    }
    http_response_code(503);
    exit('OpenClaw settings are temporarily unavailable. Refresh the status before trying again.');
}

require dirname(__DIR__).'/templates/openclaw-settings.php';
