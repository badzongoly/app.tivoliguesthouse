<?php
declare(strict_types=1);

use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Service\OwnerBriefing;
use Tivoli\Service\OwnerBriefingCases;
use Tivoli\Service\ReminderSources;

// Run once per process on a quiet, marked synthetic fixture. Optional arguments:
// [combined|reference] ["YYYY-MM-DD HH:MM:SS" in UTC]. Never emit source rows or exception details.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
$mode = $argv[1] ?? 'combined';
$clock = $argv[2] ?? '2026-12-17 07:10:00';
$actor = filter_var(getenv('TIVOLI_FINANCE_OWNER_USER_ID'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$actor || $argc > 3 || !in_array($mode, ['combined','reference'], true)) exit(2);
$now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $clock, new DateTimeZone('UTC'));
if (!$now || $now->format('Y-m-d H:i:s') !== $clock) exit(2);
putenv('TIVOLI_OWNER_PROFILE=0');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_error_handler(static function (int $severity): bool {
    if (error_reporting() & $severity) throw new RuntimeException();
    return true;
});

$blocked = true;
try {
    require dirname(__DIR__,2).'/bootstrap/stays.php';
    $access = access_service();
    SyntheticGuard::verify($access);
    $config = access_config();
    $sources = new ReminderSources($access, $clock, $config);
    $repo = $access->repo;
    $db = $repo->db;
    $grants = $repo->privileges($actor);
    if ($sources->owner() !== $actor || !$sources->active($actor)
        || !in_array('reports.view', $grants, true) || $db->inTransaction()) exit(3);

    $briefing = new OwnerBriefing($repo);
    $blocked = false;
    $start = hrtime(true);
    if ($mode === 'combined') {
        $result = $briefing->combined($access, $actor, $config, $now);
    } else {
        // Original full reminder source without opening an inbox or generating any reminders.
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            if (!$db->inTransaction() || !$sources->active($actor)) throw new RuntimeException();
            $snapshot = $sources->all($actor, true);
            if (($snapshot['coverage']['weekly'] ?? '') === 'available') {
                $names = [];
                foreach ($snapshot['rows'] as $key => $row) {
                    if ($row['resolved'] || !str_starts_with($row['key'], 'routine:')) continue;
                    $id = (int)($row['responsible_id'] ?? 0);
                    if ($id < 1) continue;
                    $names[$id] ??= $repo->run('SELECT name FROM users WHERE id=?', [$id])->fetchColumn()
                        ?: 'Staff account #'.$id;
                    $snapshot['rows'][$key]['responsible'] = $names[$id];
                }
            }
            $cases = OwnerBriefingCases::project($snapshot, $clock);
            if (!$db->inTransaction()) throw new RuntimeException();
        } finally {
            if ($db->inTransaction() && !$db->rollBack()) throw new RuntimeException();
        }
        unset($snapshot);
        $sources->reset();
        $figures = $briefing->read($now);
        if ($sources->owner() !== $actor || !$sources->active($actor)
            || array_diff($grants, $repo->privileges($actor))) throw new RuntimeException();
        $result = compact('figures', 'cases');
    }
    $elapsed = hrtime(true) - $start;
    if ($db->inTransaction()) throw new RuntimeException();
    // Sample memory before serializing to exclude the fingerprint's temporary copy.
    echo json_encode([
        'elapsed_ns'=>$elapsed,
        'peak_bytes'=>memory_get_peak_usage(false),
        'peak_allocated_bytes'=>memory_get_peak_usage(true),
        'sha256'=>hash('sha256', serialize($result)),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    exit($blocked ? 3 : 1);
}
