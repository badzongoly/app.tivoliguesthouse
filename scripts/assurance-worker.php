<?php
declare(strict_types=1);

use Tivoli\Assurance\Schedule;
use Tivoli\Assurance\ScheduleService;
use Tivoli\Assurance\SyntheticGuard;

// No default target. A disabled or misspelled invocation must not even load a connection.
if (PHP_SAPI !== 'cli') exit(1);
$test = ($argv[1] ?? '') === '--test' && $argc === 4 && getenv('TIVOLI_TEST_MODE') === '1';
$approved = ($argv[1] ?? '') === '--production' && $argc === 2
    && getenv('TIVOLI_TEST_MODE') === '0' && getenv('TIVOLI_ASSURANCE_WORKER') === '1';
if (!$test && !$approved) {
    fwrite(STDERR, "No approved revenue assurance schedule.\n");
    exit(2);
}
require dirname(__DIR__).'/bootstrap/security.php';
try {
    $actor = filter_var(getenv('TIVOLI_FINANCE_OWNER_USER_ID'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$actor) throw new RuntimeException('An explicit owner binding is required.');
    if ($test) {
        [, , $first, $time] = $argv;
        if ((access_config()['assurance_model']['mode'] ?? 'off') !== 'off') {
            throw new RuntimeException('Disable model calls for this scheduling rehearsal.');
        }
    } else {
        $config = access_config();
        $schedule = $config['assurance'] ?? [];
        $baseUrl = $config['base_url'] ?? '';
        $base = parse_url($baseUrl);
        $host = strtolower(rtrim($base['host'] ?? '', '.'));
        $owner = filter_var($config['finance_owner_user_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (($schedule['worker_enabled'] ?? false) !== true
            || $owner !== $actor || !filter_var($baseUrl, FILTER_VALIDATE_URL)
            || ($base['scheme'] ?? '') !== 'https' || !$host || $host === 'localhost'
            || isset($base['user']) || isset($base['pass']) || isset($base['query']) || isset($base['fragment'])
            || filter_var($host, FILTER_VALIDATE_IP) || str_ends_with('.'.$host, '.app.tivoliguesthouse.com')
            || !hash_equals((string)($schedule['approved_base_url_hash'] ?? ''), hash('sha256', $baseUrl))
            || !hash_equals((string)($schedule['approved_dsn_hash'] ?? ''), hash('sha256', $config['dsn']))) {
            throw new RuntimeException('Unapproved schedule target.');
        }
        $first = $schedule['first_due_day'] ?? '';
        $time = $schedule['ghana_time'] ?? '';
    }
    $now = new DateTimeImmutable('now');
    Schedule::due($now, $first, $time);
    $access = access_service();
    if ($test) SyntheticGuard::verify($access);
    // Generate in-app reports only. There is deliberately no configured external sender.
    $result = (new ScheduleService($access))->tick($actor, $now, $first, $time);
    echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
} catch (Throwable) {
    fwrite(STDERR, "Revenue assurance worker stopped. Review the target, owner and last checkpoint.\n");
    exit(1);
}
