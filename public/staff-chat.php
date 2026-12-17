<?php
declare(strict_types=1);

use Tivoli\Repository\StaffChatRepository;
use Tivoli\Security\PermissionDenied;

if (isset($_GET['feed'])) require dirname(__DIR__).'/src/Security/require_browser_json.php';
require dirname(__DIR__).'/src/Security/require_login.php';

function chat_id(mixed $value): int
{
    if (!is_string($value) || !preg_match('/\A[1-9][0-9]*\z/', $value)
        || (string)(int)$value !== $value) {
        throw new InvalidArgumentException('Invalid message number.');
    }
    return (int)$value;
}

function chat_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$actor = (int)$user['id'];
try {
    $ready = (new StaffChatRepository(access_service()->repo))->installed();
} catch (Throwable $e) {
    $ready = false;
}
if (!isset($_GET['feed'])) {
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    try {
        if ($ready && $method === 'GET') {
            access_service()->audit($actor, 'chat.opened', 'staff_chat', null, 'succeeded');
        }
    } catch (Throwable $e) {
        $ready = false;
    }
    if (!$ready) http_response_code(503);
    $layoutPage = 'staff-chat';
    $layoutTitle = 'Staff Chat';
    require dirname(__DIR__).'/templates/layouts/start.php';
    if ($ready) {
        require dirname(__DIR__).'/templates/chat/index.php';
    } else {
        echo '<h1>Staff Chat</h1><p>Chat is unavailable. Please contact your administrator.</p>';
    }
    require dirname(__DIR__).'/templates/layouts/end.php';
    exit;
}

try {
    if (!$ready) chat_response(['error'=>'Staff Chat is temporarily unavailable.'], 503);
    // This value only detects a stale tab on a shared device. The session owns the identity.
    if (($_GET['actor'] ?? null) !== (string)$actor) {
        throw new PermissionDenied('Account changed.');
    }
    if ($method === 'GET' && $_GET['feed'] === 'unread' && count($_GET) === 2) {
        session_write_close();
        chat_response(['unread'=>(new StaffChatRepository(access_service()->repo))->unread($actor)]);
    }
    if ($_GET['feed'] !== '1' || array_diff(array_keys($_GET), ['feed','actor','before','after'])) {
        throw new InvalidArgumentException('Invalid feed.');
    }
    if ($method === 'GET') {
        session_write_close();
        chat_response($chat->history(
            isset($_GET['before']) ? chat_id($_GET['before']) : null,
            isset($_GET['after']) ? chat_id($_GET['after']) : null
        ));
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        chat_response(['error'=>'Unsupported method.'], 405);
    }
    access_check_csrf();
    if (isset($_GET['before']) || isset($_GET['after']) || $_FILES || count(array_filter($_POST, 'is_string')) !== count($_POST)) {
        throw new InvalidArgumentException('Invalid fields.');
    }
    $action = $_POST['action'] ?? '';
    if ($action === 'read' && !array_diff(array_keys($_POST), ['action','csrf','through'])) {
        chat_response(['unread'=>$chat->read(chat_id($_POST['through'] ?? null))]);
    }
    if ($action === 'send' && !array_diff(array_keys($_POST), ['action','csrf','operation_key','body'])) {
        $message = $chat->send($_POST['operation_key'] ?? '', $_POST['body'] ?? '');
        $_SESSION['last_seen'] = time();
        chat_response(['message'=>$message]);
    }
    throw new InvalidArgumentException('Invalid action.');
} catch (PermissionDenied $e) {
    chat_response(['error'=>'Reopen Staff Chat.'], 403);
} catch (InvalidArgumentException $e) {
    chat_response(['error'=>'Check the message and try again.'], 400);
} catch (DomainException $e) {
    chat_response(['error'=>'This send was already used for a different message.'], 409);
} catch (OverflowException $e) {
    header('Retry-After: 60');
    chat_response(['error'=>'Please wait a minute before sending again.'], 429);
} catch (Throwable $e) {
    if (http_response_code() === 403) chat_response(['error'=>'Reopen Staff Chat.'], 403);
    chat_response(['error'=>'Staff Chat is temporarily unavailable.'], 503);
}
