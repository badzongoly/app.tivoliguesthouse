<?php
declare(strict_types=1);

// Offline. No application configuration, sessions, network or database access.
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\ReminderService;

if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__, 2);
if (($argv[1] ?? '') === 'browser') {
    unset($_SERVER['HTTP_SEC_FETCH_SITE']);
    if (isset($argv[2])) $_SERVER['HTTP_SEC_FETCH_SITE'] = $argv[2];
    http_response_code(200);
    register_shutdown_function(static fn() => print('|' . http_response_code()));
    require $root.'/src/Security/require_browser_json.php';
    echo 'continue';
    exit;
}
require $root.'/bootstrap/security.php';
$checks = 0;
function checkGuard(bool $test, string $reason): void
{
    global $checks;
    if (!$test) throw new RuntimeException($reason);
    $checks++;
}
checkGuard(method_exists(ReminderService::class, 'verifiedStatuses'), 'Signed statuses must be verifiable before opening a database connection');
$secret = bin2hex(random_bytes(32));
$config = ['notifications'=>['whatsapp'=>['sender_id'=>'123456789','app_secret'=>$secret]]];
$status = ['id'=>'synthetic', 'timestamp'=>'1796896800', 'status'=>'delivered'];
$value = ['metadata'=>['phone_number_id'=>'123456789'], 'statuses'=>[$status]];
$encode = static fn(array $values): string => json_encode(
    ['entry'=>[['changes'=>array_map(static fn($v)=>['value'=>$v], $values)]]], JSON_THROW_ON_ERROR);
$sign = static fn(string $body): string => 'sha256='.hash_hmac('sha256', $body, $secret);
$valid = $encode([$value]);
checkGuard(ReminderService::verifiedStatuses($valid,$sign($valid),$config) === [$status], 'Expected a verified delivery status');
$messages = $encode([['metadata'=>$value['metadata'],'messages'=>[['id'=>'incoming']]]]);
checkGuard(ReminderService::verifiedStatuses($messages,$sign($messages),$config) === [], 'Incoming messages must never become delivery receipts');
$deny = static function(string $body, string $signature, array $cfg, string $label): void {
    try {
        ReminderService::verifiedStatuses($body, $signature, $cfg);
    } catch (PermissionDenied|InvalidArgumentException|JsonException $expected) {
        checkGuard(true, $label);
        return;
    }
    throw new RuntimeException("Accepted $label");
};
$deny($valid.' ', $sign($valid), $config, 'modified bytes');
$deny($valid, '', $config, 'missing signature');
foreach (['sender_id'=>['',null,[],123456789], 'app_secret'=>['',null,[],false]] as $key=>$bad) {
    foreach ($bad as $item) {
        $cfg = $config;
        $cfg['notifications']['whatsapp'][$key] = $item;
        $deny($valid, $sign($valid), $cfg, 'invalid callback configuration');
    }
}
foreach ([
    'invalid JSON'=>'{', 'empty JSON'=>'{}', 'oversize'=>str_repeat(' ',100001).$valid,
    'bad entries'=>'{"entry":true}', 'empty entries'=>'{"entry":[]}',
    'bad changes'=>'{"entry":[{"changes":{"0":{}}}]}',
    'wrong sender'=>$encode([['metadata'=>['phone_number_id'=>'2222'],'statuses'=>[$status]]]),
    'missing sender'=>$encode([['statuses'=>[$status]]]),
    'invalid status list'=>$encode([['statuses'=>'failed'] + $value]),
    'invalid status type'=>$encode([['statuses'=>[['id'=>[]] + $status]] + $value]),
    'malformed second status'=>$encode([$value, ['statuses'=>[['timestamp'=>'x'] + $status]] + $value]),
    'invalid callback data'=>$encode([['statuses'=>[['biz_opaque_callback_data'=>[]] + $status]] + $value]),
] as $label=>$body) {
    $deny($body, $sign($body), $config, $label);
}
foreach ([null,'same-origin','same-site','cross-site','none','unknown'] as $site) {
    $command = [PHP_BINARY, '-n', __FILE__, 'browser'];
    if ($site !== null) $command[] = $site;
    $process = proc_open($command, [1=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch browser guard test.');
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $allow = $site === null || $site === 'same-origin';
    checkGuard(proc_close($process) === 0 && ($allow ? $result === 'continue|200' :
        str_ends_with($result, '|403') && !str_contains($result, 'continue')), 'Unexpected browser JSON access for '.($site ?? 'no header'));
}
echo "API guards passed $checks checks\n";
