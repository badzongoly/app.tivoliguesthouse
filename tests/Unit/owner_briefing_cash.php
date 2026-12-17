<?php
declare(strict_types=1);

use Tivoli\Domain\Finance\CashResolution;
use Tivoli\Repository\AccessRepository;
use Tivoli\Repository\ReceiptAccounting;
use Tivoli\Repository\ReceiptReallocation;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceService;

if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});

// Offline only. No driver, DSN, application bootstrap or database.
final class BriefingCashDb extends PDO
{
    public bool $snapshot = true;
    public int $journalReads = 0;
    public int $receiptReads = 0;

    public function __construct(public array $payments, public array $events) {}
    public function inTransaction(): bool { return $this->snapshot; }

    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (!str_starts_with($query, 'SELECT ') || str_contains($query, 'FOR UPDATE')) {
            throw new LogicException('Unexpected mutation or lock');
        }
        return new BriefingCashQuery($this, $query);
    }
}

final class BriefingCashQuery extends PDOStatement
{
    private ?array $rows = null;
    private array $args = [];
    public function __construct(private BriefingCashDb $db, private string $sql) {}
    public function execute(?array $params=null): bool
    {
        $this->args = $params ?? [];
        if (substr_count($this->sql, '?') !== count($this->args)) throw new LogicException('Invalid bindings');
        return true;
    }

    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT, int $cursorOffset=0): mixed
    {
        if (str_contains($this->sql,'FROM finance_events f JOIN users')) {
            $this->rows ??= $this->fetchAll();
            return array_shift($this->rows) ?? false;
        }
        if (str_contains($this->sql, 'FROM users u JOIN security_accounts')) return ['active'=>1];
        throw new LogicException('Unexpected account query');
    }

    public function fetchColumn(int $column=0): mixed
    {
        if (str_contains($this->sql, 'SELECT payment_cursor')) return 10;
        if (str_contains($this->sql, 'finance_schema') || str_contains($this->sql, 'security_user_roles')) return 1;
        throw new LogicException('Unexpected setup query');
    }

    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (str_contains($this->sql, 'SELECT DISTINCT p.code')) return ['reports.view'];
        if (str_contains($this->sql, 'FROM payments p LEFT JOIN stay_receipts')) {
            ++$this->db->receiptReads;
            if ($this->args !== [10] || !str_contains($this->sql, 'JOIN rooms room')) {
                throw new LogicException('Unexpected cash receipt scope');
            }
            return array_values(array_filter($this->db->payments, static fn($p) => $p['cash_room'] !== null));
        }
        if (str_contains($this->sql, "kind='rc_posted'")) {
            return array_values(array_filter($this->db->events, static fn($e) => $e['kind'] === 'rc_posted'));
        }
        if (str_contains($this->sql, 'FROM finance_events f JOIN users')) {
            if (!$this->args) ++$this->db->journalReads;
            return array_values(array_filter($this->db->events, fn($e) => !$this->args || $e['kind'] === $this->args[0]));
        }
        throw new LogicException('Unexpected projection query');
    }
}

$receipt = static fn(int $id, string $amount, int $day, int $actor, string $method='cash', ?int $room=1) => [
    'id'=>$id, 'amount'=>$amount, 'method'=>$method, 'created_at'=>"2026-12-$day 09:00:00",
    'actor_id'=>$actor, 'reference_no'=>'Test '.$id, 'cash_room'=>$room,
];
$payments = [
    $receipt(11, '100.03', 15, 3), $receipt(12, '50.07', 16, 4), $receipt(13, '30.00', 17, 3, 'momo'),
    $receipt(14, '99.00', 15, 3), $receipt(15, '0.00', 15, 3), $receipt(16, '9.00', 15, 3, 'cash', null),
    $receipt(17, '45.00', 15, 3), $receipt(18, '25.00', 15, 3, 'card'),
];
$event = static fn(int $id, string $kind, string $type, int $target, int $amount, array $data, int $actor=3, int $day=17) => [
    'id'=>$id, 'kind'=>$kind, 'target_type'=>$type, 'target_id'=>(string)$target, 'amount_minor'=>(string)$amount,
    'created_at'=>"2026-12-$day 10:00:00", 'effective_date'=>"2026-12-$day", 'actor_id'=>$actor,
    'actor_name'=>'Account '.$actor, 'payload'=>json_encode($data, JSON_THROW_ON_ERROR),
];
$events = [
    $event(201, 'income_recorded', 'income', 0, 1802, ['method'=>'cash', 'payer'=>'Test', 'activity'=>'Sales'], 4, 15),
    $event(202, 'income_recorded', 'income', 0, 4000, ['method'=>'momo'], 4, 15),
    $event(203, 'cash_transfer_sent', 'handover', 0, 4000, ['recipient_id'=>4, 'allocations'=>[11=>4000]]),
    $event(204, 'cash_transfer_acknowledged', 'handover', 203, 4000, [], 4),
    $event(205, 'cash_transfer_sent', 'handover', 0, 2000, ['recipient_id'=>3, 'allocations'=>[12=>2000]], 4),
    $event(206, 'cd_acknowledged', 'handover', 205, 1000, ['allocations'=>[12=>1000]]),
    $event(207, 'cd_cash_returned', 'handover', 205, 500, ['allocations'=>[12=>500]], 4),
    $event(208, 'deposit_recorded', 'deposit', 0, 6000, [
        'allocations'=>[11=>3000, 12=>2000, 'income:201'=>1000], 'fee'=>50,
        'custody_allocations'=>[11=>[4=>3000], 12=>[4=>2000], 'income:201'=>[4=>1000]],
    ], 4),
    $event(209, 'deposit_confirmed', 'deposit', 208, 6000, ['fee'=>50]),
    $event(210, 'deposit_recorded', 'deposit', 0, 4000, [
        'allocations'=>[11=>3000, 12=>500, 'income:201'=>500],
        'custody_allocations'=>[11=>[3=>3000], 12=>[3=>500], 'income:201'=>[4=>500]],
    ]),
    $event(211, 'cd_credit', 'deposit', 210, 1500, ['allocations'=>[11=>1000, 12=>500]]),
    $event(212, 'cd_reversed', 'deposit', 210, 400, ['allocations'=>[11=>400]]),
    $event(213, 'cd_cash_returned', 'deposit', 210, 900, [
        'allocations'=>[11=>700, 'income:201'=>200], 'custody_parts'=>[11=>[3=>700], 'income:201'=>[4=>200]],
    ]),
    $event(214, 'deposit_recorded', 'deposit', 0, 1000, ['allocations'=>[14=>1000]]),
    $event(215, 'ra_cash_view', 'cash_event', 214, 0, ['data'=>['allocations'=>[13=>1000]]]),
    $event(216, 'deposit_recorded', 'deposit', 0, 4500, ['allocations'=>[17=>4500]], 3, 16),
    $event(217, 'deposit_confirmed', 'deposit', 216, 4500, []),
    $event(218, 'rc_posted', 'payment', 13, -1, ['after'=>['method'=>'cash', 'amount'=>2999]]),
    $event(219, 'rc_posted', 'payment', 14, 0, ['after'=>['method'=>'momo', 'amount'=>9900]]),
];

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$db = new BriefingCashDb($payments, $events);
$repo = new AccessRepository($db);
$finance = new FinanceService(new AccessService($repo, 'synthetic', 'synthetic', 'synthetic'), '2026-12-17 12:00:00');
$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) throw new RuntimeException($label);
    ++$count;
    echo "PASS $label\n";
};

$standard = $finance->cash();
$receipts = array_column(ReceiptAccounting::project($repo, $payments), null, 'id');
$journal = ReceiptReallocation::events($finance->events());
$index = CashResolution::index($journal);
$before = serialize([$receipts, $journal, $index]);
$briefing = $finance->briefingCash(17, $receipts, $journal, $index);
$check($briefing === $standard, 'All source amounts, dates, positions, custodian records and totals agree with Finance');
$check($db->receiptReads === 1 && $db->journalReads === 2, 'The briefing reuses the supplied receipts and full journal');
$check($before === serialize([$receipts, $journal, $index]), 'Source projections are unchanged');

$rows = array_column($briefing['rows'], null, 'id');
$check(array_keys($rows) === [11,17,'income:201',12,13], 'Cash includes effective receipt methods and cash income, excluding orphan rooms');
$check([$briefing['held'], $briefing['transit'], $briefing['converted']] === [9711,3000,11600], 'Exact amounts held, dispatched and confirmed');
$check([$briefing['due'], $briefing['overdue']] === [9712,7205], 'Due today and overdue are separate positions');
$check([$rows[11]['late'], $rows[12]['late'], $rows['income:201']['late'], $rows[17]['late']] === [true,false,true,false],
    'One shared confirmation may be late for only some allocations');
$check([$rows[11]['due'], $rows[12]['due'], $rows[13]['due']] === ['2026-12-16','2026-12-17','2026-12-18'],
    'Handovers and dispatches preserve next-day deadlines');
$check([$rows[11]['minor'], $rows[11]['reserved'], $rows[11]['confirmed'], $rows[11]['held'], $rows[11]['outstanding']]
    === [10003,5300,3600,4703,6403], 'A partial reversal and physical return affect different positions');
$check($rows[11]['custody'] === [3=>3703,4=>1000] && $rows[12]['available'] === [4=>1507,3=>500],
    'Acknowledged transfers change custody and pending transfers reserve available cash');
$check($briefing['custodians'] === [
    3=>['held'=>6202, 'reserved'=>0, 'available'=>6202],
    4=>['held'=>3509, 'reserved'=>500, 'available'=>3009],
], 'Custodian positions reconcile across receipts and income');
$check($briefing['confirmed'] === [208=>true,216=>true] && $rows[17]['outstanding'] === 0,
    'Only fully credited deposits are confirmed, including a fee-bearing deposit');
$position = $briefing['deposit_positions'][210];
$check([$position['verified'], $position['returned'], $position['remaining']] === [1100,900,2000],
    'Partial credits, reversals and returns keep the remainder in transit');
$check($briefing['deposits'][214]['original_data']['allocations'] === [14=>1000]
    && $briefing['deposits'][214]['data']['allocations'] === [13=>1000] && $rows[13]['held'] === 1999,
    'Corrected allocations use the current view and retain the original linkage');

// A bad credit must stop both projections instead of disappearing from the shorter source scan.
$db->events[] = $event(220, 'cd_credit', 'deposit', 210, 2100, ['allocations'=>[11=>2100]]);
$invalid = ReceiptReallocation::events($finance->events());
foreach (['cash', 'briefingCash'] as $method) {
    $failure = null;
    try {
        if ($method === 'cash') $finance->cash();
        else $finance->briefingCash(17, $receipts, $invalid, CashResolution::index($invalid));
    } catch (RuntimeException $error) {
        $failure = $error->getMessage();
    }
    $check($failure === 'Resolution history does not reconcile. Contact the owner.',
        "$method rejects credits exceeding the residual deposit");
}

foreach ([[18, true], [17, false]] as [$actor, $hasSnapshot]) {
    $db->snapshot = $hasSnapshot;
    $denied = false;
    try {
        $finance->briefingCash($actor, $receipts, $journal, $index);
    } catch (PermissionDenied) {
        $denied = true;
    }
    $check($denied, $actor === 18 ? 'Other administrators cannot open the owner projection' : 'A snapshot is required');
}
echo "Owner briefing cash: $count checks passed\n";
