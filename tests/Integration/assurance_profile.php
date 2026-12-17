<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

// One process per sample on an unchanged, marked synthetic fixture. Arguments are
// daily|weekly, optional completed end date, optional fixed UTC clock. No report is saved.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1' || $argc > 4) exit(2);
ini_set('display_errors','0');
ini_set('log_errors','0');
putenv('TIVOLI_OWNER_PROFILE=0');
set_error_handler(static function (int $severity): bool {
    if (error_reporting() & $severity) throw new \RuntimeException();
    return true;
});

// Pin relative ages and the date boundary in this test process only.
function gmdate(string $format, ?int $timestamp=null): string
{
    return \gmdate($format,$timestamp ?? PROFILE_TIME);
}

try {
    $clock = $argv[3] ?? '2026-12-17 07:10:00';
    $now = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$clock,new \DateTimeZone('UTC'));
    if (!$now || $now->format('Y-m-d H:i:s')!==$clock) exit(2);
    define(__NAMESPACE__.'\PROFILE_TIME',$now->getTimestamp());
    require dirname(__DIR__,2).'/bootstrap/stays.php';
    $access = access_service();
    SyntheticGuard::verify($access);
    $actor = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
    if ((access_config()['assurance_model']['mode'] ?? 'off')!=='off'
        || !(new ReportService($access))->allowed($actor)) exit(3);
    $window = ReportService::period($argv[1] ?? 'daily',$argv[2] ?? '',$now);
    $start = hrtime(true);
    $result = (new ReportSnapshot($access))->read($actor,$window);
    $elapsed = hrtime(true)-$start;
    if ($access->repo->db->inTransaction() || !hash_equals($result['digest'],ReportSnapshot::digest($result))) exit(1);
    echo json_encode(['seconds'=>round($elapsed/1e9,3),'peak_mib'=>memory_get_peak_usage(true)/1048576,
        'digest'=>$result['digest'],'complete'=>$result['complete']],JSON_THROW_ON_ERROR),"\n";
} catch (\Throwable) {
    fwrite(STDERR,"Unable to verify the isolated report profile.\n");
    exit(1);
}
