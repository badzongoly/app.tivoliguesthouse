<?php
declare(strict_types=1);

use Tivoli\Assurance\FinanceLedger;
use Tivoli\Assurance\Investigations;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceService;
use Tivoli\Service\OwnerExceptionService;

// Compare the report adapter with the ordinary locked register on the same synthetic snapshot.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function registerCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}

// No HR bootstrap. The encrypted projection itself is tested in owner_briefing_payroll.php.
final class RegisterPayrollFixture
{
    public function __construct(private AccessService $access) {}
    public function owner(int $actor): bool { return $actor === 17; }
    public function briefingPositions(int $actor): array
    {
        return [70=>['period'=>'2028-04','status'=>'review','due'=>null,'recovery_due'=>0,
            'published_current'=>false,'source_errors'=>false]];
    }
    public function detail(int $actor, int $id): array
    {
        $events = $this->access->repo->db->events;
        return $this->briefingPositions($actor)[$id] + [
            'root'=>$events[70] + ['data'=>['period'=>'2028-04']], 'history'=>[$events[71]],
        ];
    }
}
class_alias(RegisterPayrollFixture::class, Tivoli\Service\PayrollService::class);

final class RegisterStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private Closure $query) {}
    public function execute(?array $params=null): bool { $this->rows=($this->query)($params ?? []); return true; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT,
        int $cursorOffset=0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $mode === PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
    public function fetchColumn(int $column=0): mixed { return $this->rows[0][$column] ?? false; }
}

final class RegisterSnapshot extends PDO
{
    public bool $reading=true, $limited=false, $missing=false, $write=false, $ownerRead=false, $failAudit=false;
    public int $audits=0;
    public int $cash=0, $full=0, $batches=0, $links=0;
    public array $events=[];
    public function __construct() {}
    public function inTransaction(): bool { return $this->reading; }
    public function exec(string $statement): int|false
    {
        if (!$this->ownerRead || $this->reading) throw new LogicException('Unexpected transaction.');
        if ($statement === 'START TRANSACTION READ ONLY') $this->reading=true;
        elseif ($statement !== 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') throw new LogicException('Unexpected statement.');
        return 0;
    }
    public function commit(): bool { $this->reading=false; return true; }
    public function rollBack(): bool { $this->reading=false; return true; }
    public function prepare(string $sql, array $options=[]): PDOStatement|false
    {
        if ($this->ownerRead && !$this->reading && str_starts_with($sql,'INSERT INTO security_audit')) {
            if ($this->failAudit) throw new PDOException('Required access audit unavailable.');
            return new RegisterStatement(function (array $p): array {
                if ($p[1]!=='owner_exceptions.viewed') throw new LogicException('Unexpected access audit.');
                ++$this->audits;
                return [];
            });
        }
        if ((!$this->reading && !$this->ownerRead) || !str_starts_with($sql,'SELECT ') || str_contains($sql,'FOR UPDATE')) {
            $this->write = true;
            throw new LogicException('Expected an existing read-only snapshot.');
        }
        return new RegisterStatement(function (array $p) use ($sql): array {
            if (str_contains($sql,'FROM users u JOIN security_accounts')) {
                return $p ? [['active'=>1,'must_change_password'=>0]] : [[17],[23]];
            }
            if (str_starts_with($sql,'SELECT DISTINCT p.code')) {
                $privileges=['reports.view','payments.view','bookings.manage','rooms.manage','sales.view',
                    'stock.manage','expenses.manage','expenses.approve','hr.salary'];
                if ($this->limited) array_pop($privileges);
                return array_map(static fn($v)=>[$v],$privileges);
            }
            if (str_contains($sql,'FROM security_user_roles') || str_contains($sql,'stay_schema')) return [[1]];
            if (str_starts_with($sql,'SELECT name FROM users')) return [['PRIVATE']];
            if (str_starts_with($sql,'SELECT id,name FROM users WHERE id IN')) {
                return array_map(static fn($id)=>['id'=>$id,'name'=>'PRIVATE'],$p);
            }
            if ($this->ownerRead && str_starts_with($sql,'SELECT id FROM stay_room_audits WHERE result')) return [[127]];
            if ($this->ownerRead && str_starts_with($sql,'SELECT a.*,r.name location FROM stay_room_audits')) {
                return [['id'=>127,'room_id'=>16,'location'=>'Room A','result'=>'unsafe','reason'=>'Original issue',
                    'owner'=>'Original assignment','actor_id'=>21,'created_at'=>'2028-04-04 10:00:00']];
            }
            if ($this->ownerRead && str_starts_with($sql,'SELECT a.id,r.name location,a.result')) {
                return [['id'=>127,'location'=>'Room A','result'=>'unsafe','original_comment'=>'Original issue',
                    'legacy_owner'=>'Original assignment']];
            }
            if ($this->ownerRead && str_starts_with($sql,'SELECT target_id FROM security_audit')) return [[str_repeat('c',32)]];
            if ($this->ownerRead && str_contains($sql,"target_type='area_audit'")) {
                $audit=['id'=>12,'target_id'=>str_repeat('c',32),'action'=>'stay.area_audit','actor_id'=>21,
                    'occurred_at'=>'2028-04-04 10:00:00','details'=>'{"area":"Hall","area_id":17,"result":"fail","owner":"First","comment":"Check"}'];
                $follow=['id'=>14,'target_id'=>str_repeat('c',32),'action'=>'stay.area_followup',
                    'details'=>'{"owner":"Current","due_date":"2028-04-08","status":"completed"}'];
                if (str_contains($sql,'action IN')) return [$audit,$follow];
                return [str_contains($sql,"action='stay.area_audit'") ? $audit : $follow];
            }
            if (str_contains($sql,'FROM finance_events f JOIN users u')) {
                if (str_contains($sql,"WHERE f.target_type='period'")) {
                    return array_values(array_filter($this->events,static fn($e)=>$e['target_id']===$p[0] && $e['target_type']==='period'));
                }
                if (str_contains($sql,'WHERE kind=?')) return [];
                if (str_contains($sql,'ORDER BY f.id LIMIT 512')) {
                    ++$this->batches;
                    return array_slice(array_filter($this->events,static fn($e)=>!$p || $e['id']>$p[0]),0,512);
                }
                ++$this->full;
                return array_values($this->events);
            }
            if (str_contains($sql,'FROM payments p LEFT JOIN stay_receipts')) {
                if (str_contains($sql,'JOIN bookings b') && !str_contains($sql,'LEFT JOIN bookings b')) ++$this->cash;
                $base=['actor_id'=>23,'booking_id'=>7,'cash_room'=>1,'created_at'=>'2028-04-04 10:00:00'];
                return [['id'=>1,'method'=>'momo','amount'=>'32.07']+$base,
                    ['id'=>2,'method'=>'cash','amount'=>'63.00']+$base];
            }
            if (str_starts_with($sql,'SELECT p.id FROM payments p JOIN bookings b')) {
                ++$this->links;
                $found=$this->missing ? [1] : [1,2];
                return array_map(static fn($id)=>[$id],array_values(array_intersect($p,$found)));
            }
            if (str_starts_with($sql,'SELECT id FROM finance_schema') || str_contains($sql,"table_name='finance_schema'")) return [[1]];
            if (str_starts_with($sql,'SELECT payment_cursor FROM finance_schema')) return [[0]];
            if (str_starts_with($sql,'SELECT id,amount FROM expenses')) return [['id'=>28,'amount'=>'10.00']];
            if (str_starts_with($sql,'SELECT * FROM stay_departures')) {
                return [['booking_id'=>8,'balance_minor'=>2000,'refund_cursor'=>0]];
            }
            if (str_starts_with($sql,'SELECT b.id,b.status,b.rate_per_night,room.name room_name')) {
                return [['id'=>8,'status'=>'departed','rate_per_night'=>'23.00','room_name'=>'PRIVATE']];
            }
            if (str_starts_with($sql,'SELECT id,actor_id,created_at,payload,kind FROM finance_events')) {
                return array_reverse(array_filter($this->events,static fn($e)=>
                    $e['target_type']===$p[0] && in_array($e['kind'],array_slice($p,1),true)));
            }
            if (str_contains($sql,"FROM finance_events WHERE (target_type='handover'")) {
                return [$this->events[10],$this->events[12],$this->events[999]];
            }
            if (str_contains($sql,"target_id LIKE 'week:%'")) {
                return [['id'=>30,'target_id'=>'week:2028-04-03','kind'=>'period_locked',
                    'created_at'=>'2028-04-07 17:00:00','carried'=>'[{"id":1},{"id":2}]',
                    'case_id'=>null,'close_id'=>null]];
            }
            if (str_starts_with($sql,'SELECT s.*,u.name actor_name FROM expense_submissions s')) {
                $base=['amount'=>'12.34','actor_name'=>'PRIVATE','submitted_by'=>23,
                    'submitted_at'=>'2028-04-01 10:00:00','reviewed_by'=>17,'review_reason'=>'PRIVATE'];
                return [['id'=>3,'status'=>'pending','reviewed_at'=>null]+$base,
                    ['id'=>2,'status'=>'rejected','reviewed_at'=>'2028-04-03 10:00:00']+$base,
                    ['id'=>1,'status'=>'approved','reviewed_at'=>'2028-04-02 10:00:00']+$base];
            }
            if (str_contains($sql,"WHERE e.id=? AND e.kind='provider_requested'")) return [$this->events[60]];
            if (str_contains($sql,"WHERE e.target_type='purchase_source' AND e.target_id=?")) return [$this->events[62]];
            if (str_starts_with($sql,'SELECT * FROM finance_events') && str_contains($sql,"kind='request_approved'")) {
                return [$this->events[61]];
            }
            if (str_starts_with($sql,'SELECT p.id provider_id')) {
                if (str_contains($sql,"a.kind='request_approved'")) {
                    return [['provider_id'=>60,'payload'=>$this->events[60]['payload'],'amount_minor'=>1800]];
                }
                if (str_contains($sql,"'pc_followup'")) return [['provider_id'=>60]+$this->events[62]];
            }
            return [];
        });
    }
}

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$now='2028-04-08 10:00:00';
$db = new RegisterSnapshot();
$access = new AccessService(new AccessRepository($db),'synthetic','cli','synthetic');
$event = static function (int $id,string $type,int|string $target,string $kind,array $data=[],int $amount=0) use ($db): void {
    $db->events[$id]=['id'=>$id,'kind'=>$kind,'target_type'=>$type,'target_id'=>(string)$target,
        'actor_id'=>23,'actor_name'=>'PRIVATE','amount_minor'=>$amount,'effective_date'=>'2028-04-04',
        'created_at'=>'2028-04-04 11:00:00','payload'=>json_encode($data,JSON_THROW_ON_ERROR)];
};
$event(-2,'payment',1,'cd_credit',['case_id'=>10],107);
$event(0,'payment',1,'cd_reversed',['case_id'=>10],7);
$event(10,'cash_discrepancy',0,'cd_reported',['source_type'=>'payment','source_id'=>1]);
$event(11,'payment',1,'cd_credit',['case_id'=>10],807);
$event(12,'cash_discrepancy',10,'cd_followup',['assignee_id'=>23,'due'=>'2028-04-05']);
$event(13,'payment',1,'cd_reversed',['case_id'=>10],100);
$event(20,'handover',0,'handover_submitted',['recipient_id'=>17]);
$event(21,'handover',20,'handover_acknowledged',['discrepancy'=>true]);
$event(30,'purchase',0,'purchase_unapproved',['title'=>'PRIVATE','estimate'=>529]);
$event(31,'purchase',0,'purchase_requested',['estimate'=>1000]);
$event(32,'purchase',31,'purchase_received',['exception'=>false,'cost'=>1000]);
$event(33,'purchase',31,'purchase_posted',['expense_id'=>28]);
$event(34,'purchase',31,'purchase_paid',['expense_id'=>28,'amount'=>700,'method'=>'momo',
    'reference'=>'PRIVATE','payer_id'=>23,'paid_at'=>'2028-04-04 10:00:00']);
$event(35,'expense',28,'cost_paid',['purchase_id'=>31,'purchase_payment_id'=>34,'method'=>'momo',
    'reference'=>'PRIVATE','paid_by'=>23,'actual_paid_at'=>'2028-04-04 10:00:00'],700);
$event(36,'expense',28,'pc_posted',['source_type'=>'purchase','source_id'=>31,'cost_delta'=>-50,
    'received_delta'=>0,'return_qty'=>0,'payment_id'=>35,'paid_delta'=>-25]);
$event(40,'receipt_correction',0,'rc_requested',['proposal'=>['payment_id'=>1,'delta'=>700]]);
$event(41,'receipt_correction',40,'rc_revised',['proposal'=>['payment_id'=>2,'delta'=>-300]]);
$event(42,'receipt_correction',0,'rc_requested',['proposal'=>['payment_id'=>1,'delta'=>700]]);
$event(43,'receipt_correction',42,'rc_rejected');
$event(60,'provider',0,'provider_requested',['payee'=>'PRIVATE','payable'=>1800],1800);
$event(61,'request',60,'request_approved',[],1800);
$event(62,'purchase_source','provider:60','pc_followup',['note'=>'PRIVATE']);
$event(70,'payroll',0,'payroll_draft');
$event(71,'payroll',70,'payroll_prepared');
$event(72,'housekeeping',0,'hk_started',['room_name'=>'PRIVATE']);
$event(73,'housekeeping',72,'hk_completed',['done'=>array_fill(0,200,'PRIVATE')]);
$event(74,'housekeeping',72,'hk_exception_requested',['owner_authorized'=>true]);
$event(75,'housekeeping',72,'hk_inspected',['decision'=>'release','self'=>true]);
$event(76,'housekeeping',72,'hk_followup',['inspection_id'=>75]);
$event(77,'stock_issue',0,'si_reported',['kind'=>'damage','qty'=>350]);
$event(78,'stock_issue',77,'si_corrected',['qty_after'=>700]);
$event(80,'payment',7,'rc_posted',['booking_id'=>8],999);
$event(81,'booking',8,'gc_posted',[],1200);
$event(82,'booking',8,'rc_snapshot',['cursor'=>80]);
$event(83,'booking',8,'gc_snapshot',['cursor'=>81]);
$event(84,'booking',8,'departure_reported',['room_cleared'=>true]);
$event(85,'departure_incident',84,'departure_confirmed',['owner_id'=>17]);
$event(86,'departure_incident',84,'departure_followup',['owner_id'=>23,'due'=>'2028-04-09']);
$event(87,'payment',7,'rc_posted',['booking_id'=>8],375);
$event(88,'booking',8,'gc_posted',[],-175);
$audit=['kind'=>'area','source_id'=>str_repeat('a',32),'location'=>'PRIVATE','result'=>'unsafe','comment'=>'PRIVATE'];
$event(90,'weekly_audit',0,'wa_created',['source'=>$audit]);
$event(91,'weekly_audit',90,'wa_source',['source'=>$audit]);
$event(92,'weekly_audit',90,'wa_assigned',['assignee'=>23,'due_date'=>'2028-04-07']);
for ($i=93; $i<600; ++$i) $event($i,'day','2028-04-04','day_closed',['note'=>'PRIVATE']);
$event(999,'cash_discrepancy',10,'cd_reopened',['reason'=>'PRIVATE']);

$cash = (new FinanceService($access,$now))->cash();
$reference = (new OwnerExceptionService($access,$now))->reminderSources(17,true);
registerCheck(!array_diff($reference['coverage'],['available']) && $db->links===2, 'Original owner register reads all synthetic feeds');
$db->cash=$db->full=$db->links=0;
$report = OwnerExceptionService::assuranceSources($access,17,$now,$cash);
registerCheck(!$db->cash && !$db->full && $db->batches===2 && $db->links===1,
    'The report reuses cash, pages the journal and batches original and revised source checks');
registerCheck($report['coverage']===$reference['coverage'] && array_column($report['rows'],'key')===array_column($reference['rows'],'key'),
    'Coverage and ordered keys include every resolved and unresolved record');
$rows=array_column($report['rows'],null,'key');
foreach ($reference['rows'] as $row) {
    $actual=$rows[$row['key']];
    foreach (['category','state','resolved','decision','responsible_id','due','amount_minor','critical','unavailable'] as $field) {
        if ($actual[$field]!==$row[$field]) throw new RuntimeException("Different $field for ".$row['key']);
    }
    $events=array_map(static fn($e)=>array_intersect_key($e,['id'=>1,'kind'=>1,'at'=>1]),$row['history']);
    if ($events!==$actual['history']) throw new RuntimeException('Different timeline for '.$row['key']);
}
registerCheck($rows['discrepancy:10']['amount_minor']===2400 && $rows['discrepancy:10']['facts']['Verified Amount']==='GHS 8.07'
    && $rows['discrepancy:10']['history'][0]['kind']==='cd_reopened' && $rows['receipt_correction:40']['amount_minor']===-300,
    'Negative and zero journal IDs, reversals, revisions and reopening across pages retain exact amounts and chronology');
registerCheck($rows['purchase:31']['amount_minor']===275 && $rows['purchase:31']['state']==='Approved Cost · Settlement Still Due',
    'Linked purchase payments and later corrections retain both payout evidence and the remaining amount');
registerCheck($rows['recovery:8']['amount_minor']===1450 && $rows['recovery:8']['responsible_id']===23
    && $rows['recovery:8']['due']==='2028-04-09', 'Recovery uses both frozen cursors, later signed amounts and current assignment');
registerCheck($rows['weekly:90']['critical'] && $rows['weekly:90']['due']==='2028-04-07'
    && $rows['housekeeping:72']['resolved'] && $rows['stock_issue:77']['quantity']==='7.00 Units',
    'Weekly safety, housekeeping follow-up and corrected stock quantities survive journal compaction');
registerCheck($rows['expense:1']['history'][0]['kind']==='expense_approved' && $rows['expense:2']['history'][0]['kind']==='expense_rejected'
    && $rows['provider:60']['history'][0]['kind']==='pc_followup' && $rows['payroll:70']['history'][0]['kind']==='payroll_prepared',
    'Closed expense decisions, payroll history and provider follow-ups remain available');
$findings=static function (array $source) use ($access,$cash,$now): array {
    return (new Investigations($access,$now))->collect(17,'2028-04-03','2028-04-07',$source['rows'],$cash,[]);
};
$actual=$findings($report);
registerCheck($actual===$findings($reference) && !str_contains(json_encode($report,JSON_THROW_ON_ERROR),'PRIVATE'),
    'Complete investigation results match exactly without raw labels, names or notes');
registerCheck(!array_diff(['Approved at source','Rejected at source','Reopened for evidence review'],array_column($actual,'status')),
    'Weekly carries use historical expense decisions and the difference uses the latest event');
registerCheck(OwnerExceptionService::assuranceSources($access,17,$now)===$report && $db->cash===1,
    'Without shared cash the independent source produces the same result');
$db->missing=true;
$missing=OwnerExceptionService::assuranceSources($access,17,$now,$cash);
registerCheck($missing['coverage']['receipt_correction']==='unavailable'
    && array_column($missing['rows'],null,'key')['receipt_correction:40']['unavailable'],
    'An absent revised payment remains unavailable even when the original exists');
foreach ([18,17] as $actor) {
    $db->limited=$actor===17;
    try {
        OwnerExceptionService::assuranceSources($access,$actor,$now,$cash);
        throw new LogicException('Unauthorized call accepted.');
    } catch (PermissionDenied) {}
}
$db->limited=$db->reading=false;
try {
    OwnerExceptionService::assuranceSources($access,17,$now,$cash);
    throw new LogicException('Missing snapshot accepted.');
} catch (RuntimeException) {}
registerCheck(!$db->write,'Owner, report privileges and caller snapshot are required, with no writes or locks');

// The full register, unlike the assurance report, must retain every authorized detail and access audit.
$db->ownerRead=$db->reading=true;
$db->missing=false;
$event(1000,'stock_count',0,'count_started');
$event(1001,'stock_count',1000,'count_cancelled',['reason'=>'PRIVATE']);
$event(1002,'wallet','business','deposit_recorded',['allocations'=>[2=>1200],'fee'=>50,'note'=>'PRIVATE'],1200);
$event(1003,'deposit',1002,'deposit_confirmed',['credit_minor'=>1150,'fee'=>50,'comment'=>'PRIVATE'],1200);
$service = new OwnerExceptionService($access,$now);
$locked = $service->reminderSources(17,true);
$db->reading=false;
$db->cash=$db->full=$db->links=$db->batches=0;
$unlocked = $service->reminderSources(17);
registerCheck($locked===$unlocked && !$db->reading && $db->audits===1,
    'Unlocked reminder sources exactly match the locked register, including comments, actors, links and history');
$cases=array_column($unlocked['rows'],null,'key');
$area=$cases['legacy_area:'.str_repeat('c',32)];
registerCheck($area['resolved'] && $area['facts']['Original Owner Note']==='Current'
    && $cases['legacy_room:127']['critical'] && $cases['legacy_room:127']['facts']['Original Comment']==='Original issue',
    'Original room evidence and the latest area assignment remain visible to the authorized owner');
registerCheck(!$db->cash && !$db->full && $db->batches===2 && $db->links===1,
    'The ordinary owner snapshot reuses cash and batches source links without rereading the full journal');
$view = $service->read(17,['key'=>'stock_count:1000','view'=>'activity']);
$expected=array_column($locked['rows'],null,'key')['stock_count:1000']+['overdue'=>false];
registerCheck($view['selected']===$expected && $view['selected']['history'][0]['comment']==='PRIVATE'
    && $view['activity'][0]['id']===1003 && $view['activity'][0]['comment']==='PRIVATE'
    && $db->audits===2 && !$db->reading && !$db->write, 'Selected details, newest activity and required access audit survive refresh');
$db->failAudit=true;
try {
    $service->read(17);
    throw new LogicException('Missing mandatory audit accepted.');
} catch (PDOException) {}
registerCheck(!$db->reading && $db->audits===2,'Failed required audit cannot return an owner page or retain a transaction');
$db->ownerRead=$db->failAudit=false;

// An invalid unrelated event on page two must fail the full journal, never a stored close.
$db->reading=true;
$db->events=[];
$event(-1,'payment',3,'cd_credit',[],21);
$event(0,'payment',3,'cd_reversed',[],2);
for ($n=1;$n<=511;++$n) $event($n,'test',0,'unrelated');
$db->events[511]['payload']='{';
$event(512,'period','week:2028-03-27','period_locked',['snapshot'=>['profit'=>-63]]);
$event(513,'request',7,'cost_paid',[],13);
$ledger = new FinanceLedger($access,17);
try {
    $ledger->events($access);
    throw new LogicException('Corrupt page accepted.');
} catch (JsonException) {}
$finance = new FinanceService($access,$now);
$week = $finance->assuranceWeek('2028-03-27',$ledger,null,null);
registerCheck($week===$finance->weeklyReview('2028-03-27') && $week['snapshot']===['profit'=>-63],
    'Stored weekly figures remain available independently of a later damaged journal entry');
$db->events[511]['payload']='{}';
$pages=$db->batches;
$events=$ledger->events($access);
registerCheck(array_column($events,'id')===[-1,0,513] && $ledger->events($access)===$events && $db->batches===$pages+2,
    'Failed reads discard partial results and clean pages retain legacy IDs in order without rereading');
$db->limited=true;
try {
    $ledger->events($access);
    throw new LogicException('Cached ledger bypassed a missing privilege.');
} catch (PermissionDenied) {}
$db->limited=false;
try {
    $ledger->events(new AccessService(new AccessRepository(new RegisterSnapshot()),'synthetic','cli','synthetic'));
    throw new LogicException('Wrong connection accepted.');
} catch (RuntimeException) {}
$db->reading=false;
try {
    $ledger->events($access);
    throw new LogicException('Ended transaction accepted.');
} catch (RuntimeException) {}
registerCheck(!$db->write,'A reusable journal still checks every grant, connection and transaction');
