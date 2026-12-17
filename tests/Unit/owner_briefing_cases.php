<?php
declare(strict_types=1);

use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\OwnerBriefingCases;

if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});

$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) throw new RuntimeException($label);
    ++$count;
    echo "PASS $label\n";
};

$now = '2026-12-17 00:00:00';
$case = static fn(string $key, array $fields = []) => $fields + [
    'key'=>$key, 'title'=>'Synthetic case', 'reference'=>'Record #1', 'category'=>'Money',
    'state'=>'Open', 'responsible'=>'Not Assigned', 'responsible_id'=>null, 'due'=>'',
    'resolved'=>false, 'critical'=>false, 'decision'=>false, 'unavailable'=>false,
    'amount_minor'=>null, 'path'=>'finance.php?page=deposits#finance-action',
    'history'=>[['comment'=>'private note']], 'facts'=>['Other'=>'private evidence'],
];
$depositPath = 'finance.php?page=deposits&form=deposit_confirm&id=81#finance-action';
$fixtures = [
    $case('stock_count:9'),
    $case('cash:income-3', ['due'=>'2026-12-17', 'amount_minor'=>6500]),
    $case('deposit:81', ['due'=>'2026-12-16', 'decision'=>true, 'amount_minor'=>10200, 'path'=>$depositPath]),
    $case('cash:91', ['due'=>'2026-12-15', 'amount_minor'=>2101, 'facts'=>['Cash Custody'=>'Staff A, Staff B']]),
    $case('discrepancy:46', ['decision'=>true, 'amount_minor'=>0]),
    $case('weekly:18', ['critical'=>true, 'category'=>'Property', 'path'=>'weekly-audits.php?id=18#audit-action']),
    $case('unavailable:recovery', ['unavailable'=>true, 'path'=>'']),
    $case('recovery:42', ['decision'=>true, 'state'=>'Guest Credit / Refund Review', 'amount_minor'=>-501]),
    $case('expense:2', ['state'=>'Different Authorized Reviewer Required']),
    $case('receipt_correction:21', ['decision'=>true]),
    $case('routine:2026-12-14', ['category'=>'Property', 'path'=>'weekly-audits.php?page=room&range=all#audit-action']),
    $case('stock_issue:14', ['resolved'=>true, 'critical'=>true, 'decision'=>true]),
];
$coverage = ['recovery'=>'unavailable', 'payroll'=>'restricted', 'weekly'=>'available'];
$result = OwnerBriefingCases::project(compact('coverage') + ['rows'=>$fixtures], $now);
$rows = array_column($result['rows'], null, 'key');
$check($result['open']===11 && $result['decisions']===4 && $result['critical']===1 && $result['overdue']===2,
    'Open totals exclude resolved cases and use the UTC date boundary');
$check(array_slice(array_keys($rows),0,4)===['weekly:18','unavailable:recovery','cash:91','deposit:81'],
    'Critical and missing sources surface first, followed by oldest past deadlines');
$check($result['unavailable'] && $result['limited'] && $rows['unavailable:recovery']['path']==='',
    'Missing evidence and restricted coverage stay visible without invented links');
$check($rows['cash:income-3']['priority']==='Due today' && !$rows['cash:income-3']['overdue'],
    'Next-day deposit due today is still on time');
$check($rows['cash:91']['responsible']==='Staff A, Staff B' && $rows['cash:91']['amount_minor']===2101
    && str_contains($rows['cash:91']['recommendation'],'in full'), 'Current custodians and free cash use the source amount');
$check($rows['deposit:81']['amount_minor']===10200 && str_contains($rows['deposit:81']['recommendation'],'wallet')
    && str_contains($rows['deposit:81']['why'],'dispatched'), 'Deposited cash awaits wallet evidence without a second deposit');
$check($rows['deposit:81']['path']===$depositPath && $rows['deposit:81']['register_path']==='owner-exceptions.php?key=deposit%3A81#exception-action',
    'The original workflow and register selection preserve the source ID');
$check($rows['discrepancy:46']['amount_minor']===0 && $rows['recovery:42']['amount_minor']===-501,
    'An open zero-balance dispute and a guest credit keep their exact signed positions');
$check(str_contains($rows['expense:2']['recommendation'],'another authorized reviewer')
    && str_contains($rows['receipt_correction:21']['recommendation'],'original'),
    'Self-review and correction shortcuts are excluded');
$check($rows['routine:2026-12-14']['register_path']==='' && str_starts_with($rows['routine:2026-12-14']['path'],'weekly-audits.php'),
    'Routine reminders lead directly to weekly audits without fabricated register records');
$check(!str_contains(json_encode($result, JSON_THROW_ON_ERROR),'private '), 'Raw source comments, history and evidence are omitted');
$limited = OwnerBriefingCases::project(['coverage'=>['weekly'=>'restricted'], 'rows'=>[$fixtures[10]]], $now);
$check($limited['limited'] && !$limited['open'], 'Weekly reminders cannot bypass restricted property access');
$checks = OwnerBriefingCases::project(['coverage'=>['routines'=>'unavailable'], 'rows'=>[]], $now);
$check($checks['unavailable'] && !$checks['limited'], 'A failed source never implies a complete empty queue');
$bulk = [];
for ($i=1; $i<=55; ++$i) $bulk[] = $case('stock_count:'.$i);
$bulk[] = $case('cash:99', ['due'=>'2020-06-13']);
$all = OwnerBriefingCases::project(['coverage'=>[], 'rows'=>$bulk], $now);
$check($all['open']===56 && $all['rows'][0]['key']==='cash:99', 'Prioritization considers work beyond the first register page');

// Exercise the real owner/register/reminder adapters with an offline source that cannot connect or persist.
final class BriefingFixtureDb extends PDO
{
    public bool $transaction;
    public bool $rolledBack = false;
    public bool $attemptedWrite = false;
    public array $journalCursors = [];

    public function __construct(public readonly string $scenario)
    {
        $this->transaction = $scenario === 'caller snapshot';
    }

    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (!str_starts_with($query, 'SELECT ') || str_contains($query, 'FOR UPDATE')) {
            $this->attemptedWrite = true;
            throw new LogicException('Unexpected mutation or lock');
        }
        return new BriefingFixtureQuery($this, $query);
    }

    public function exec(string $statement): int|false
    {
        if ($statement === 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') $this->transaction = true;
        elseif ($statement !== 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') throw new LogicException('Unexpected statement');
        return 0;
    }

    public function inTransaction(): bool { return $this->transaction; }
    public function rollBack(): bool
    {
        if ($this->scenario === 'rollback failed') return false;
        $this->transaction = false;
        $this->rolledBack = true;
        return true;
    }
}

final class BriefingFixtureQuery extends PDOStatement
{
    private array $args = [];
    public function __construct(private BriefingFixtureDb $fixture, private string $sql) {}
    public function execute(?array $params=null): bool { $this->args = $params ?? []; return true; }

    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT, int $cursorOffset=0): mixed
    {
        if (!str_contains($this->sql, 'FROM users u JOIN security_accounts')) return false;
        return ['active'=>1, 'must_change_password'=>$this->fixture->scenario === 'password reset'];
    }

    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->fixture->scenario === 'legacy audits') {
            $open = str_repeat('a',32);
            $done = str_repeat('b',32);
            if (str_starts_with($this->sql,'SELECT id FROM stay_room_audits WHERE result')) return [25];
            if (str_starts_with($this->sql,'SELECT target_id FROM security_audit')) return [$open,$done];
            if (str_starts_with($this->sql,'SELECT a.id,r.name location,a.result')) {
                return [['id'=>25, 'location'=>'Room A', 'result'=>'unsafe']];
            }
            if (str_starts_with($this->sql,'SELECT action,target_id,details FROM security_audit')) {
                $audit = ['action'=>'stay.area_audit','details'=>'{"area":"Hall","result":"fail","comment":"PRIVATE"}'];
                return [
                    ['target_id'=>$open]+$audit, ['target_id'=>$done]+$audit,
                    ['target_id'=>$open,'action'=>'stay.area_followup','details'=>'{"due_date":"2026-12-24"}'],
                    ['target_id'=>$open,'action'=>'stay.area_followup','details'=>'{"due_date":"2026-12-28"}'],
                    ['target_id'=>$done,'action'=>'stay.area_followup','details'=>'{"status":"completed"}'],
                ];
            }
        }
        if (str_starts_with($this->sql, 'SELECT DISTINCT p.code')) {
            $revoked = $this->fixture->rolledBack && $this->fixture->scenario === 'revoked privilege';
            return $revoked ? ['reports.view'] : ['reports.view', 'rooms.manage'];
        }
        if (str_contains($this->sql, 'FROM payments p LEFT JOIN stay_receipts')) {
            return [
                ['id'=>1, 'amount'=>'25.11', 'method'=>'cash', 'created_at'=>'2026-12-15 13:15:00', 'actor_id'=>3, 'cash_room'=>1],
                ['id'=>2, 'amount'=>'77.77', 'method'=>'momo', 'created_at'=>'2026-11-16 13:15:00', 'actor_id'=>3, 'cash_room'=>2],
            ];
        }
        if (str_contains($this->sql, 'FROM finance_events f JOIN users u') && str_contains($this->sql, 'WHERE f.id>?')) {
            $cursor = $this->args[0];
            $this->fixture->journalCursors[] = $cursor;
            $base = ['actor_id'=>3, 'effective_date'=>'2026-12-16', 'created_at'=>'2026-12-16 10:00:00'];
            if ($cursor === 0) {
                $batch = [['id'=>7, 'kind'=>'deposit_recorded', 'target_type'=>'wallet', 'target_id'=>'business',
                    'payload'=>'{"allocations":{"1":400},"fee":50}', 'amount_minor'=>400] + $base];
                if ($this->fixture->scenario === 'journal boundary') {
                    // The last physical row is ignored by the reduced reader, but still advances its cursor.
                    for ($i=1; $i<=511; ++$i) {
                        $batch[] = ['id'=>7 + 2*$i, 'kind'=>'day_closed', 'target_type'=>'day',
                            'target_id'=>'2026-12-16', 'payload'=>'{}', 'amount_minor'=>0] + $base;
                    }
                }
                return $batch;
            }
            if ($cursor === 1029 && $this->fixture->scenario === 'journal boundary') {
                return [['id'=>1601, 'kind'=>'deposit_confirmed', 'target_type'=>'deposit', 'target_id'=>'7',
                    'payload'=>'{"fee":50,"credit_minor":350}', 'amount_minor'=>400] + $base];
            }
            throw new LogicException('Unexpected journal page');
        }
        if ($this->fixture->scenario === 'failed journal' && $this->args === ['n_routine']) {
            throw new RuntimeException('Synthetic journal failure');
        }
        return [];
    }

    public function fetchColumn(int $column=0): mixed
    {
        return match (true) {
            str_contains($this->sql, 'finance_schema'), str_contains($this->sql, 'security_user_roles') => 1,
            str_starts_with($this->sql, 'SELECT name FROM users') => 'Account '.$this->args[0],
            default => false,
        };
    }
}

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
foreach (['owner', 'other admin', 'password reset', 'failed journal', 'revoked privilege', 'caller snapshot'] as $scenario) {
    $db = new BriefingFixtureDb($scenario);
    $access = new AccessService(new AccessRepository($db), 'synthetic', 'synthetic', 'synthetic');
    $service = new OwnerBriefingCases($access, $now, ['audit_key'=>'synthetic']);
    $deny = in_array($scenario, ['other admin', 'password reset', 'revoked privilege'], true);
    try {
        $result = $service->read($scenario === 'other admin' ? 24 : 17);
        $rows = array_column($result['rows'], null, 'key');
        $ok = !$deny && $result['open'] === 2 && $result['overdue'] === 2
            && $rows['cash:1']['amount_minor'] === 2111 && $rows['deposit:7']['amount_minor'] === 400
            && $result['unavailable'] === ($scenario === 'failed journal');
    } catch (PermissionDenied) {
        $ok = $deny;
    }
    $check($ok && !$db->attemptedWrite && $db->inTransaction() === ($scenario === 'caller snapshot'),
        'Read-only cash split, permissions and snapshot ownership · '.$scenario);
}
$db = new BriefingFixtureDb('rollback failed');
$access = new AccessService(new AccessRepository($db), 'synthetic', 'synthetic', 'synthetic');
try {
    (new OwnerBriefingCases($access, $now, ['audit_key'=>'synthetic']))->read(17);
    throw new LogicException('Failed to close the snapshot but returned cases');
} catch (RuntimeException $error) {
    $check($error->getMessage() === 'Could not close the owner snapshot.' && !$db->attemptedWrite,
        'Standalone exception read cannot escape an unclosed transaction');
}
$db = new BriefingFixtureDb('journal boundary');
$access = new AccessService(new AccessRepository($db), 'synthetic', 'synthetic', 'synthetic');
$result = (new OwnerBriefingCases($access, $now, ['audit_key'=>'synthetic']))->read(17);
$rows = array_column($result['rows'], null, 'key');
$check($db->journalCursors === [0,1029] && !$db->attemptedWrite && !$db->inTransaction()
    && !$result['unavailable'] && $result['open'] === 1 && !isset($rows['deposit:7'])
    && $rows['cash:1']['amount_minor'] === 2111,
    'A confirmation after 512 journal events settles the deposit once and preserves the exact remaining cash');
$db = new BriefingFixtureDb('legacy audits');
$access = new AccessService(new AccessRepository($db), 'synthetic', 'synthetic', 'synthetic');
set_error_handler(static function (): never { throw new RuntimeException('Unexpected detail-only field'); });
try {
    $result = (new OwnerBriefingCases($access, $now, ['audit_key'=>'synthetic']))->read(17);
} finally {
    restore_error_handler();
}
$rows = array_column($result['rows'], null, 'key');
$check(!$result['unavailable'] && $rows['legacy_room:25']['critical'] && !$db->attemptedWrite,
    'Legacy safety findings remain critical without reading private comments');
$check($rows['legacy_area:'.str_repeat('a',32)]['due'] === '2026-12-28'
    && !isset($rows['legacy_area:'.str_repeat('b',32)]) && !str_contains(serialize($rows),'PRIVATE'),
    'Latest area follow-up wins and completed work is excluded');
echo "Owner briefing cases: $count checks passed\n";
