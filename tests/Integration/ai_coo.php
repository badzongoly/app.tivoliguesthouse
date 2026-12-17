<?php
declare(strict_types=1);

use Tivoli\Assurance\SyntheticGuard;
use Tivoli\Repository\OwnerReports;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\OwnerBriefing;
use Tivoli\Service\OwnerBriefingCases;
use Tivoli\Service\ReminderSources;

// Existing synthetic fixtures only. No seeding, session, report journal or reminder generation.
if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1') exit(2);
set_error_handler(static function (int $severity): bool {
    if (error_reporting() & $severity) throw new RuntimeException();
    return true;
});

$checks = 0;
$check = static function (bool $ok) use (&$checks): void {
    if (!$ok) throw new RuntimeException();
    ++$checks;
};
$stage = 'synthetic database guard';
$blocked = true;
try {
    require dirname(__DIR__,2).'/bootstrap/stays.php';
    $access = access_service();
    SyntheticGuard::verify($access);
    $repo = $access->repo;

    $stage = 'synthetic account fixtures';
    $now = gmdate('Y-m-d H:i:s');
    $sources = new ReminderSources($access, $now, access_config());
    $owner = (int)getenv('TIVOLI_FINANCE_OWNER_USER_ID');
    $check($owner > 0 && $sources->owner() === $owner && $sources->active($owner)
        && in_array('reports.view', $repo->privileges($owner), true));
    $other = null;
    $actors = $repo->run('SELECT user_id FROM security_accounts
        WHERE active=1 AND must_change_password=0 AND user_id<>? ORDER BY user_id', [$owner]);
    foreach ($actors->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if ($sources->active((int)$id)) {
            $other = (int)$id;
            break;
        }
    }
    $check($other !== null);

    // Fixture suites use different calendar years. Freeze the clock just after each selected day.
    $stage = 'synthetic report fixtures';
    $dates = $repo->run("SELECT
        (SELECT DATE(created_at) FROM payments WHERE created_at>=?
            GROUP BY DATE(created_at) ORDER BY COUNT(DISTINCT method) DESC, COUNT(*) DESC, DATE(created_at) DESC LIMIT 1) paid,
        (SELECT MAX(expense_date) FROM expenses WHERE expense_date>=?) expense,
        (SELECT DATE(MAX(checkout_at)) FROM bookings WHERE status='checked_out' AND checkout_at>=?) departed,
        (SELECT DATE(MAX(created_at)) FROM finance_events WHERE kind='rc_posted' AND created_at>=?) corrected",
        array_fill(0,4,'2000-01-08'))->fetch();
    $check(!empty($dates['paid']));
    $blocked = false;
    $reports = new OwnerReports($repo);
    $briefing = new OwnerBriefing($repo);
    foreach (array_unique(array_filter($dates)) as $date) {
        $stage = 'briefing snapshot';
        $clock = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+1 day')->setTime(12,0);
        // Compare the actual combined owner read on populated days, including the exception snapshot.
        $result = $briefing->combined($access, $owner, access_config(), $clock)['figures'];
        $check($result === $briefing->read($clock));
        $check(!$repo->db->inTransaction());
        foreach (['yesterday'=>$date,'previous'=>$clock->modify('-8 days')->format('Y-m-d')] as $key=>$day) {
            $actual = $result[$key];
            $period = ['start'=>$day, 'end'=>$day];
            $stage = 'daily dashboard totals';
            $daily = $reports->read(OwnerReports::filters(['view'=>'daily'] + $period, $clock));
            $check($actual['date'] === $day && $actual['receipt_scope'] === ($daily['finance'] ? 'all' : 'guest_only'));
            $check($actual['payments_minor'] === (int)$daily['payment']['minor']
                && $actual['receipt_count'] === (int)$daily['payment']['count']);
            $check($actual['occupied_rooms'] === count($daily['rooms'])
                && $actual['arrivals'] === (int)$daily['stayCounts']['arrivals']
                && $actual['departures'] === (int)$daily['stayCounts']['departures']);

            $stage = 'cash dashboard channels';
            $cash = $reports->read(OwnerReports::filters(['view'=>'cash'] + $period, $clock));
            $channels = array_fill_keys(array_keys(OwnerReports::METHODS), 0);
            foreach ($cash['methods'] as $entry) $channels[$entry['method']] = (int)$entry['minor'];
            $check($actual['channels'] === $channels && $actual['receipt_count'] === $cash['page']['count']);

            // Reconcile every posted leg on the selected day, including corrections beyond page one.
            $stage = 'monthly dashboard expense detail';
            $expenses = 0;
            $page = 1;
            do {
                $filters = OwnerReports::filters(['view'=>'monthly','detail'=>'expenses','end'=>$day,'page'=>(string)$page], $clock);
                $detail = $reports->read($filters)['detail'];
                foreach ($detail['rows'] as $row) {
                    if ($row['posting_at'] === $day) $expenses += (int)$row['minor'];
                }
            } while (++$page <= $detail['page']['pages']);
            $check($actual['expenses_minor'] === $expenses);
        }
        $stage = 'same weekday changes';
        foreach (['payments_minor','receipt_count','expenses_minor','occupied_rooms','arrivals','departures'] as $measure) {
            $check($result['change'][$measure] === $result['yesterday'][$measure] - $result['previous'][$measure]);
        }
        foreach (array_keys(OwnerReports::METHODS) as $method) {
            $check($result['change']['channels'][$method] ===
                $result['yesterday']['channels'][$method] - $result['previous']['channels'][$method]);
        }
    }

    $stage = 'non-owner case access';
    $cases = new OwnerBriefingCases($access, $now, access_config());
    $denied = false;
    try {
        $cases->read($other);
    } catch (PermissionDenied) {
        $denied = true;
    }
    $check($denied && !$repo->db->inTransaction());
    $stage = 'combined non-owner access';
    $clock = new DateTimeImmutable($now, new DateTimeZone('UTC'));
    $denied = false;
    try {
        $briefing->combined($access, $other, access_config(), $clock);
    } catch (PermissionDenied) {
        $denied = true;
    }
    $check($denied && !$repo->db->inTransaction());
    $stage = 'combined designated owner snapshot';
    $combined = $briefing->combined($access, $owner, access_config(), $clock);
    $snapshot = $combined['cases'];
    $check(!$repo->db->inTransaction() && $snapshot['as_of'] === $now);
    $check($combined['figures'] === $briefing->read($clock));
    $check(in_array('available', $snapshot['coverage'], true) && $snapshot['open'] === count($snapshot['rows']));
    $check($snapshot['critical'] === count(array_filter($snapshot['rows'], static fn($row) => $row['critical']))
        && $snapshot['overdue'] === count(array_filter($snapshot['rows'], static fn($row) => $row['overdue']))
        && $snapshot['decisions'] === count(array_filter($snapshot['rows'], static fn($row) => $row['decision'])));
    echo "PASS $checks synthetic briefing checks\n";
} catch (Throwable) {
    fwrite(STDERR, ($blocked ? 'BLOCKED ' : 'FAIL ').$stage." after $checks checks\n");
    exit($blocked ? 3 : 1);
}
