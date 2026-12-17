<?php
declare(strict_types=1);

use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Service\ReminderSources;

// Exercise the real endpoint in separate CLI sessions using marked synthetic accounts only.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
require dirname(__DIR__,2).'/bootstrap/security.php';
$scenarios = [
    'anonymous'=>401, 'clerk'=>403, 'other_admin'=>403, 'post'=>405, 'export'=>400,
    'bad_view'=>400, 'bad_case'=>400, 'wrong_scope'=>403, 'expired'=>401,
    'disabled'=>404, 'briefing'=>200, 'exceptions'=>200, 'ask'=>200, 'check'=>200,
];
if ($argc === 1) {
    foreach ($scenarios as $scenario=>$expected) {
        passthru(escapeshellarg(PHP_BINARY).' -d display_errors=0 -d log_errors=0 '.escapeshellarg(__FILE__).' '.$scenario, $code);
        if ($code !== 0) { echo 'FAIL ', $scenario, PHP_EOL; exit(1); }
    }
    exit;
}
$scenario = $argv[1];
if (!isset($scenarios[$scenario])) exit(2);
$access = access_service();
SyntheticGuard::verify($access);
$owner = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
$sources = new ReminderSources($access, gmdate('Y-m-d H:i:s'), access_config());
if ($owner < 1 || $owner !== $sources->owner() || !$sources->active($owner)) exit(3);
$id = $owner;
if ($scenario === 'clerk' || $scenario === 'other_admin') {
    $id = 0;
    $role = $scenario === 'clerk' ? 'clerk' : 'admin';
    $candidates = $access->repo->run('SELECT a.user_id FROM security_accounts a JOIN security_user_roles u ON u.user_id=a.user_id
        JOIN security_roles r ON u.role_id=r.id WHERE u.active=1 AND a.active=1 AND a.must_change_password=0
        AND a.user_id<>? AND r.name=? ORDER BY a.user_id', [$owner,$role])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($candidates as $candidate) {
        if ($sources->active((int)$candidate) && ($role === 'admin') === $access->repo->isAdmin((int)$candidate)) {
            $id = (int)$candidate;
            break;
        }
    }
    if (!$id) exit(3);
}
$_SERVER['SCRIPT_NAME'] = '/ai-coo.php';
$_SERVER['REQUEST_METHOD'] = $scenario === 'post' ? 'POST' : 'GET';
$_GET = match ($scenario) {
    'anonymous','expired','wrong_scope','check'=>['check'=>'1'],
    'export'=>['export'=>'csv'], 'bad_view'=>['view'=>['ask']], 'bad_case'=>['view'=>'ask','case'=>'1'],
    'ask','exceptions'=>['view'=>$scenario], default=>[],
};
if ($scenario === 'disabled') putenv('TIVOLI_AI_COO=0');
session_name('TIVOLISYNTHETIC');
access_session();
if ($scenario !== 'anonymous') {
    $_SESSION['user'] = $access->publicUser($access->repo->user($id));
    $_SESSION['authenticated_at'] = time() - 2100;
    $seen = $_SESSION['last_seen'] = time() - ($scenario === 'expired' ? 2000 : 20);
    $_SESSION['form_return_scope'] = bin2hex(random_bytes(16));
    if ($scenario === 'check') $_SERVER['HTTP_X_TIVOLI_BRIEFING'] = $_SESSION['form_return_scope'];
}
$failed = false;
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$failed): bool {
    if (error_reporting() & $severity) $failed = basename($file).':'.$line;
    return true;
});
http_response_code(200);
ob_start();
register_shutdown_function(static function () use ($scenario, $scenarios, &$failed, &$seen): void {
    $html = ob_get_clean();
    $status = http_response_code();
    $ok = !$failed && $status === $scenarios[$scenario] && !error_get_last();
    $ok = $ok && str_contains($html, 'id="coo-content"') === ($status === 200);
    if ($status === 200) {
        $ok = $ok && str_contains($html, 'data-check') && !str_contains($html, 'type="password"');
        if ($scenario === 'check') $ok = $ok && $_SESSION['last_seen'] === $seen && !str_contains($html,'<nav');
        else $ok = $ok && str_contains($html, 'ai-coo.js') && str_contains($html,'app-sidebar');
        if ($scenario === 'ask') $ok = $ok && str_contains($html,'id="coo-question"') && str_contains($html,'data-answer="priority"');
        if ($scenario === 'briefing') $ok = $ok && str_contains($html,'Daily Overview');
        if ($scenario === 'exceptions') $ok = $ok && str_contains($html,'Resolved Exceptions');
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    if (!$ok && ($last = error_get_last())) {
        echo 'Error at ', basename($last['file']), ' line ', (int)$last['line'], PHP_EOL;
    }
    echo ($ok ? 'PASS ' : 'FAIL '), $scenario, ' ', $status, $failed ? ' warning at '.$failed : '', PHP_EOL;
    exit($ok ? 0 : 1);
});
require dirname(__DIR__,2).'/public/ai-coo.php';
