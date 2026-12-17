<?php
declare(strict_types=1);

use Tivoli\Domain\Stay\StayRules;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\OwnerBriefing;

// Offline projection and query-boundary checks. No application bootstrap or database connection.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Tivoli\\')) {
        require dirname(__DIR__, 2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
    }
});

function checkBriefing(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}

final class BriefingStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private Closure $query) {}
    public function execute(?array $params=null): bool
    {
        $this->rows = ($this->query)($params ?? []);
        return true;
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $mode === PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT,
        int $cursorOffset=0): mixed { return $this->rows[0] ?? false; }
    public function fetchColumn(int $column=0): mixed { return $this->rows[0][$column] ?? false; }
}

final class BriefingFixture extends PDO
{
    public bool $reading = false, $finance = true;
    public int $snapshots = 0, $caseReads = 0, $figureReads = 0, $freshGrants = 0;
    public string $fail = '';
    public array $methods = [
        ['method'=>'cash','entries'=>'3','minor'=>'9007199254740993'],
        ['method'=>'momo','entries'=>1,'minor'=>'-200'],
        ['method'=>'card','entries'=>1,'minor'=>'100'],
        ['method'=>'unknown','entries'=>1,'minor'=>'1','note'=>'PRIVATE'],
    ];
    public function __construct() {}
    public function inTransaction(): bool { return $this->reading; }
    public function exec(string $statement): int|false
    {
        if ($statement === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') return 0;
        if ($statement !== 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' || $this->reading) {
            throw new LogicException('Unexpected transaction.');
        }
        ++$this->snapshots;
        $this->reading = true;
        return 0;
    }
    public function rollBack(): bool { $this->reading = false; return true; }
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (!str_starts_with($query, 'SELECT ') || str_contains($query, 'FOR UPDATE')) {
            throw new LogicException('Unexpected operation.');
        }
        return new BriefingStatement(function (array $params) use ($query): array {
            if (str_contains($query,'FROM users u JOIN security_accounts')) {
                return [['active'=>1, 'must_change_password'=>!$this->reading && $this->fail === 'reset']];
            }
            if (str_starts_with($query,'SELECT DISTINCT p.code')) {
                if (!$this->reading) ++$this->freshGrants;
                return !$this->reading && $this->fail === 'revoked' ? [['reports.view']] : [['reports.view'],['rooms.manage']];
            }
            if (str_contains($query,'FROM security_user_roles')) {
                return !$this->reading && $this->fail === 'removed' ? [] : [[1]];
            }
            if (str_contains($query,"table_name='hr_staff'")) return [];
            if (str_contains($query,"table_name='finance_schema'") || $query === 'SELECT id FROM finance_schema WHERE id=1') {
                return $this->finance ? [[1]] : [];
            }
            if (!$this->reading) throw new LogicException('Operational read outside the snapshot.');
            if ($params === ['n_routine']) ++$this->caseReads;
            $source = match (true) {
                str_contains($query,'GROUP BY x.method') => 'payments',
                str_contains($query,'WHERE e.expense_date=?') => 'expenses',
                str_contains($query,'COUNT(DISTINCT occupied)') => 'stays',
                default => null,
            };
            if ($source === null) return []; // Empty synthetic case feeds.
            ++$this->figureReads;
            $date = substr($params[$source === 'stays' ? 2 : 0],0,10);
            $previous = $date === '2028-02-22';
            $from = $date.' 00:00:00';
            $until = ($previous ? '2028-02-23' : '2028-03-01').' 00:00:00';
            $expected = match ($source) {
                'payments' => $this->finance ? [$from,$until,$from,$until] : [$from,$until],
                'expenses' => [$date],
                'stays' => [$until,$until,$from,$until,$from,$until],
            };
            if ($params !== $expected || (!$previous && $date !== '2028-02-29')) {
                throw new LogicException('Incorrect completed-day window.');
            }
            if ($previous && ($this->fail === $source || $this->fail === 'disconnect')) {
                if ($this->fail === 'disconnect') $this->reading = false;
                throw new PDOException('PRIVATE failure details');
            }
            return match ($source) {
                'payments' => $previous ? [] : $this->methods,
                'expenses' => [['minor'=>$previous ? '1500' : '-1']],
                'stays' => [['occupied_rooms'=>$previous ? '2' : '1','occupied_stays'=>2,
                    'arrivals'=>$previous ? '1' : '0','departures'=>$previous ? '0' : '3']],
            };
        });
    }
}

$db = new BriefingFixture();
$reader = new OwnerBriefing(new AccessRepository($db));
$now = new DateTimeImmutable('2028-03-02 00:30:00+02:00');
$result = $reader->read($now);
$day = $result['yesterday'];
$previous = $result['previous'];
$change = $result['change'];
checkBriefing($day['date'] === '2028-02-29' && $previous['date'] === '2028-02-22'
    && $db->snapshots === 1 && !$db->reading, 'both UTC days use one read-only snapshot across leap day');
// Fixed Daily Overview expectations for this fixture. The integration test compares the live projections.
$dashboard = [
    'payments_recorded'=>'90071992547408.94', 'receipt_count'=>6, 'receipt_scope'=>'all',
    'occupied_rooms'=>1, 'arrivals'=>0, 'departures'=>3, 'room_conflicts'=>1,
];
checkBriefing(StayRules::decimal($day['payments_minor']) === $dashboard['payments_recorded']
    && $day['receipt_count'] === $dashboard['receipt_count'] && $day['receipt_scope'] === $dashboard['receipt_scope']
    && $day['occupied_rooms'] === $dashboard['occupied_rooms'] && $day['arrivals'] === $dashboard['arrivals']
    && $day['departures'] === $dashboard['departures'] && count($day['warnings']) === $dashboard['room_conflicts'],
    'projection matches synthetic Daily Overview totals, entry count and overlapping stays');
checkBriefing($day['channels'] === ['cash'=>9007199254740993,'momo'=>-200,'card'=>100,'bank'=>0,'other'=>0,'unknown'=>1]
    && $previous['payments_minor'] === 0 && $previous['receipt_count'] === 0 && $previous['warnings'] === []
    && !str_contains(json_encode($result,JSON_THROW_ON_ERROR),'PRIVATE'), 'all payment methods, recorded zeros and privacy');
checkBriefing($change === ['payments_minor'=>9007199254740894,'receipt_count'=>6,'expenses_minor'=>-1501,
    'occupied_rooms'=>-1,'arrivals'=>-1,'departures'=>3,'channels'=>$day['channels']],
    'signed exact changes against the same weekday');
foreach (['expenses'=>'expenses_minor','payments'=>'payments_minor','stays'=>'occupied_rooms'] as $fault=>$measure) {
    $db->fail = $fault;
    $result = $reader->read($now);
    checkBriefing($result['previous'][$measure] === null && $result['change'][$measure] === null
        && $result['previous']['warnings'] && $result['yesterday'] === $day
        && $result['previous'][$fault === 'expenses' ? 'arrivals' : 'expenses_minor'] !== null
        && !str_contains(json_encode($result,JSON_THROW_ON_ERROR),'PRIVATE'), "$fault failure isolated and redacted");
}
$db->fail = 'disconnect';
$result = $reader->read($now);
checkBriefing($result['yesterday']['payments_minor'] === null && $result['previous']['occupied_rooms'] === null
    && $result['change']['channels'] === null, 'loss of snapshot discards both days');
$db->fail = '';
$db->finance = false;
checkBriefing($reader->read($now)['yesterday']['receipt_scope'] === 'guest_only', 'limited receipt coverage is explicit');
foreach ([null,1.5,'9223372036854775808',PHP_INT_MIN] as $unsafe) {
    $db->methods[0]['minor'] = $unsafe;
    if ($reader->read($now)['yesterday']['payments_minor'] !== null) throw new RuntimeException('Unsafe amount accepted.');
}
$db->methods = [['method'=>'cash','entries'=>1,'minor'=>PHP_INT_MAX],['method'=>'momo','entries'=>1,'minor'=>1]];
checkBriefing($reader->read($now)['yesterday']['payments_minor'] === null, 'lossy amounts and overflowing sums are unavailable');
$db->reading = true;
try {
    $reader->read($now);
    throw new RuntimeException('Nested read allowed.');
} catch (LogicException) {
    checkBriefing($db->reading, 'never close or replace another transaction');
}

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$config = ['audit_key'=>'synthetic'];
$db = new BriefingFixture();
$access = new AccessService(new AccessRepository($db), 'synthetic', 'cli', 'synthetic');
$reader = new OwnerBriefing($access->repo);
$combined = $reader->combined($access, 17, $config, $now);
checkBriefing($combined['figures']['yesterday'] === $day && $combined['cases']['as_of'] === '2028-03-01 22:30:00'
    && $db->snapshots === 1 && !$db->reading && $db->caseReads === 1 && $db->figureReads === 6 && $db->freshGrants > 0,
    'cases and both days share one snapshot, then recheck current grants');
foreach (['non-owner', 'revoked', 'removed', 'reset'] as $fault) {
    $db->fail = $fault;
    $before = $db->figureReads;
    try {
        $reader->combined($access, $fault === 'non-owner' ? 23 : 17, $config, $now);
        throw new RuntimeException('Unexpected access.');
    } catch (PermissionDenied) {
        checkBriefing(!$db->reading && $db->figureReads - $before === ($fault === 'non-owner' ? 0 : 6),
            "withhold both results on $fault");
    }
}
$db->fail = 'disconnect';
try {
    $reader->combined($access, 17, $config, $now);
    throw new RuntimeException('Partial briefing released.');
} catch (PDOException) {
    checkBriefing(!$db->reading, 'a lost snapshot cannot release a partial combined briefing');
}
try {
    (new OwnerBriefing(new AccessRepository($db)))->combined($access, 17, $config, $now);
    throw new RuntimeException('Separate repository accepted.');
} catch (LogicException) {
    checkBriefing(!$db->reading, 'combined briefing rejects a different repository');
}
$db->reading = true;
try {
    $reader->combined($access, 17, $config, $now);
    throw new RuntimeException('Caller transaction accepted.');
} catch (LogicException) {
    checkBriefing($db->reading, 'combined briefing leaves caller transactions untouched');
}
