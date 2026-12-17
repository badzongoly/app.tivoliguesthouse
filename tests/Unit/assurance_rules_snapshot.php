<?php
declare(strict_types=1);
/** Offline contract for the selector and rule wiring. No DSN, connection, bootstrap or database. */
require dirname(__DIR__,2).'/vendor/autoload.php';

use Tivoli\Assurance\Investigations;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;

if (PHP_SAPI!=='cli') exit(2);

final class RuleFixtureStatement extends PDOStatement
{
    private array $rows=[];
    public function __construct(private RuleFixturePdo $fixture,private string $sql) {}
    public function execute(?array $params=null): bool
    {
        if (substr_count($this->sql,'?')!==count($params??[])) throw new RuntimeException('Parameter mismatch');
        $this->rows=$this->fixture->source($this->sql,$params??[]);
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0): mixed
    {
        return array_shift($this->rows)??false;
    }
    public function fetchColumn(int $column=0): mixed
    {
        return array_values($this->rows[0]??[])[$column]??false;
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array
    {
        return $mode===PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
}

final class RuleFixturePdo extends PDO
{
    public bool $transaction=true;
    public bool $active=true;
    public bool $reset=false;
    public bool $missingGrant=false;
    public int $reads=0;
    public array $activeStays=[];
    public function __construct() {}
    public function inTransaction(): bool { return $this->transaction; }
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if (!str_starts_with($query,'SELECT ') || str_contains($query,'FOR UPDATE')) {
            throw new LogicException('Unexpected mutation or lock');
        }
        return new RuleFixtureStatement($this,$query);
    }
    public function source(string $sql,array $values): array
    {
        if (str_contains($sql,'FROM users u JOIN security_accounts')) return [['id'=>$values[0],'active'=>$this->active,'must_change_password'=>$this->reset]];
        if (str_contains($sql,'FROM security_user_roles ur JOIN security_roles')) return [[1]];
        if (str_contains($sql,'SELECT DISTINCT p.code')) {
            $grants=['reports.view','payments.view','bookings.manage','rooms.manage','sales.view','stock.manage',
                'expenses.manage','expenses.approve','hr.salary'];
            if ($this->missingGrant) array_pop($grants);
            return array_map(static fn($v)=>[$v],$grants);
        }
        if (str_contains($sql,'information_schema.tables')) return str_contains($sql,'hr_staff')?[]:[[1]];
        if (str_starts_with($sql,'SELECT id FROM finance_schema')) return [[1]];
        ++$this->reads;
        if (str_contains($sql,"target_type='handover' AND kind IN")) {
            return [
                ['kind'=>'cash_transfer_sent','id'=>65,'target_type'=>'handover','target_id'=>'0','amount_minor'=>20000,
                    'payload'=>'{"allocations":{"100":20000}}'],
                ['kind'=>'cd_reported','id'=>66,'target_type'=>'cash_discrepancy','target_id'=>'0','amount_minor'=>0,
                    'payload'=>'{"source_type":"handover","source_id":65,"category":"disputed","reason":"PRIVATE"}'],
                ['kind'=>'cd_acknowledged','id'=>67,'target_type'=>'handover','target_id'=>'65','amount_minor'=>18000,
                    'payload'=>'{"allocations":{"100":18000}}'],
                ['kind'=>'cd_followup','id'=>68,'target_type'=>'cash_discrepancy','target_id'=>'66','amount_minor'=>0,
                    'payload'=>'{"due":"2026-12-18"}']
            ];
        }
        if (str_contains($sql,"target_id LIKE 'week:%'")) {
            return [['id'=>'222','target_id'=>'week:2026-11-30','kind'=>'period_locked','created_at'=>'2026-12-07 08:00:00',
                'carried'=>'[{"id":32,"due":"2026-12-11","amount_minor":1100,"owner_name":"PRIVATE"}]',
                'case_id'=>null,'close_id'=>null]];
        }
        if (str_contains($sql,'FROM stay_incidentals q')) {
            if (!str_contains($sql,"q.status='pending' AND NOT (EXISTS") || !str_contains($sql,"'reviewed'")) {
                throw new LogicException('Incomplete incidental follow-up filter');
            }
            return [['id'=>15,'booking_id'=>67,'amount_minor'=>3000,'status'=>'checked_out','created_at'=>'2026-12-11 13:15:00']];
        }
        if (str_contains($sql,"WHERE b.operational_status='active'")) return $this->activeStays;
        if (str_starts_with($sql,'SELECT * FROM stay_details WHERE booking_id=')) {
            throw new LogicException('Original bill lookup for '.(int)$values[0]);
        }
        if (str_contains($sql,'FROM payments p LEFT JOIN stay_receipts')) {
            return [
                ['id'=>15,'booking_id'=>81,'method'=>'momo','amount'=>'25.00','reference_no'=>'PRIVATE','created_at'=>'2026-12-10 15:00:00'],
                ['id'=>16,'booking_id'=>82,'method'=>'momo','amount'=>'25.00','reference_no'=>'PRIVATE','created_at'=>'2026-12-13 11:00:00'],
                ['id'=>19,'booking_id'=>88,'method'=>'cash','amount'=>'25.00','reference_no'=>'','created_at'=>'2026-12-13 11:00:00'],
                ['id'=>20,'booking_id'=>88,'method'=>'cash','amount'=>'25.00','reference_no'=>'','created_at'=>'2026-12-13 11:00:00']
            ];
        }
        if (str_contains($sql,"kind='rc_posted'")) {
            return [['id'=>90,'target_id'=>16,'payload'=>'{"after":{"amount":0,"method":"momo","reference":"PRIVATE"}}']];
        }
        if (str_contains($sql,"kind='income_recorded'")) return [];
        if (str_contains($sql,'FROM expenses e')) {
            if ($values!==['2026-12-13','2026-12-13',1]) throw new RuntimeException('Wrong bounds');
            return [['id'=>55,'expense_date'=>'2026-12-13','amount_minor'=>3000,'created_at'=>'2026-12-13 12:00:00']];
        }
        if (str_contains($sql,"kind IN ('rc_posted'")) return [
            ['kind'=>'rc_posted','target_type'=>'payment','target_id'=>88,'id'=>92,'request_id'=>20,'created_at'=>'2026-12-13 15:02:00'],
            ['kind'=>'rc_posted','target_type'=>'payment','target_id'=>88,'id'=>94,'request_id'=>22,'created_at'=>'2026-12-13 15:05:00']
        ];
        throw new LogicException('Unknown query in offline contract');
    }
}

$checks=0;
function expectSnapshot(bool $ok,string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException("Failed $label");
    ++$checks;
}
$previous=getenv('TIVOLI_FINANCE_OWNER_USER_ID');
putenv('TIVOLI_FINANCE_OWNER_USER_ID=1');
try {
    $fixture=new RuleFixturePdo();
    $service=new Investigations(new AccessService(new AccessRepository($fixture),'test','127.0.0.1','synthetic'),
        '2026-12-14 08:00:00');
    $rows=[['key'=>'expense:32','category'=>'Approvals','history'=>[['kind'=>'expense_submitted','at'=>'2026-12-01 10:00:00']],
        'amount_minor'=>1100,'unavailable'=>false,'resolved'=>false]];
    for ($i=1;$i<=51;++$i) {
        $rows[]=['key'=>'recovery:'.$i,'category'=>'Money','state'=>'Guest Recovery Due','unavailable'=>false,'resolved'=>false,
            'amount_minor'=>100,'title'=>'PRIVATE','path'=>'https://invalid.invalid/PRIVATE','history'=>[]];
    }
    $rows[]=['key'=>'discrepancy:66','category'=>'Money','unavailable'=>false,'resolved'=>false,'history'=>[],
        'amount_minor'=>2000,'due'=>'2026-12-18'];
    $cash=['rows'=>[['id'=>100,'created_at'=>'2026-12-13 13:15:00','minor'=>20000,'actor_id'=>4,'due'=>'2026-12-14',
        'available'=>[4=>0,5=>18000],'transfer_reserved'=>[4=>2000],'custody'=>[4=>2000,5=>18000]]]];
    $run=fn(int $actor,?array $bills=null)=>$service->collect($actor,'2026-12-13','2026-12-13',$rows,$cash,['2026-12-13'=>['state'=>'closed']],$bills);
    $findings=$run(1);
    $counts=array_count_values(array_column($findings,'rule'));
    expectSnapshot($counts['unpaid_departure']===51,'unpaged output');
    expectSnapshot($counts['pending_incidental']===1,'undecided charge');
    expectSnapshot($counts['weekly_carry']===1 && $counts['approval_evidence']===1,'carry displaces pending submission, direct expense remains');
    expectSnapshot($counts['correction_review']===1,'corrections grouped by source');
    expectSnapshot($counts['duplicate_receipt']===1 && !isset($counts['duplicate_reference']),'current corrected position excludes duplicate void');
    $byRule=array_column($findings,null,'rule');
    expectSnapshot($byRule['handover']['amount_minor']===2000 && $byRule['handover']['due']==='2026-12-14'
        && $byRule['cash_deposit']['amount_minor']===18000,'partial handover and recipient custody are disjoint');
    expectSnapshot(count($findings)===58 && count(array_unique(array_column($findings,'key')))===58,'all identities are unique');
    expectSnapshot(!str_contains(json_encode($findings,JSON_THROW_ON_ERROR),'PRIVATE'),'no imported titles, paths, references, or names');
    expectSnapshot($run(1)===$findings,'repeatable snapshot');
    $fixture->activeStays=[
        ['id'=>'90','stay_type'=>'short','due_at'=>'2026-12-14 07:59:59','checkin_at'=>'2026-12-14 05:12:00'],
        ['id'=>'91','stay_type'=>'overnight','checkin_at'=>'2026-12-12 17:05:00'],
        ['id'=>'92','stay_type'=>'overnight','checkin_at'=>'2026-12-13 09:00:00','rate_per_night'=>null]
    ];
    $bills=[91=>['balance'=>4511,'legacy_unknown'=>false],90=>['balance'=>-100,'legacy_unknown'=>false],
        92=>['balance'=>1234,'legacy_unknown'=>true]];
    $cached=$run(1,$bills);
    $active=array_values(array_filter($cached,static fn($f)=>$f['rule']==='active_balance'));
    expectSnapshot(count($cached)===count($findings)+3 && array_column($active,'amount_minor')===[0,4511]
        && array_column($active,'source')===['Stay #90','Stay #91'],'same-snapshot bills preserve exact amounts and ordering without reloading');
    $unknown=array_values(array_filter($cached,static fn($f)=>$f['rule']==='evidence_gap'));
    expectSnapshot(count($unknown)===1 && $unknown[0]['source']==='Stay #92' && $unknown[0]['amount_minor']===null,
        'validated unknown-rate balance remains an evidence gap, never a measured debt');
    unset($bills[92]);
    $fallback=false;
    try { $run(1,$bills); }
    catch (LogicException $e) { $fallback=$e->getMessage()==='Original bill lookup for 92'; }
    expectSnapshot($fallback,'unavailable metric bill falls back to original lookup for that stay');
    $reads=$fixture->reads;
    foreach (['wrong_owner','missing_grant','inactive','must_change_password','outside_snapshot'] as $case) {
        $fixture->transaction=$case!=='outside_snapshot';
        $fixture->active=$case!=='inactive';
        $fixture->reset=$case==='must_change_password';
        $fixture->missingGrant=$case==='missing_grant';
        $denied=false;
        try { $run($case==='wrong_owner'?2:1,$bills); }
        catch (PermissionDenied) { $denied=$case!=='outside_snapshot'; }
        catch (RuntimeException $e) { $denied=$case==='outside_snapshot' && str_contains($e->getMessage(),'active assurance snapshot'); }
        expectSnapshot($denied && $reads===$fixture->reads,$case.' blocks all business reads');
    }
} finally {
    putenv($previous===false?'TIVOLI_FINANCE_OWNER_USER_ID':'TIVOLI_FINANCE_OWNER_USER_ID='.$previous);
}
echo "$checks offline source checks passed\n";
