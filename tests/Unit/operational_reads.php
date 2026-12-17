<?php
declare(strict_types=1);
use Tivoli\Repository\AccessRepository;
use Tivoli\Repository\StockAvailability;
use Tivoli\Service\AccessService;
use Tivoli\Service\HousekeepingService;
use Tivoli\Service\StayService;
use Tivoli\Security\PermissionDenied;

if (PHP_SAPI!=='cli') exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';
function operationalCheck(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('Failed '.$label);
    echo "PASS $label\n";
}

/** SQL-shaped fixed rows. No DSN, local configuration or external services. */
final class OperationalDb extends PDO
{
    public bool $reading=true, $allowed=true;
    public int $calls=0;
    public array $issues=[], $history=[], $rooms=[], $attempts=[], $actions=[], $bookings=[], $faults=[];
    public array $stays=[], $reports=[], $decisions=[], $audits=[], $billed=[];
    public function __construct() {}
    public function inTransaction(): bool { return $this->reading; }
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        if ((!str_starts_with($query,'SELECT ') && !str_starts_with($query,'INSERT INTO security_audit('))
            || str_contains($query,'FOR UPDATE')) throw new LogicException('Unexpected writer');
        ++$this->calls;
        return new class($this,$query) extends PDOStatement {
            private array $rows=[];
            public function __construct(private OperationalDb $fixture,private string $query) {}
            public function execute(?array $params=null): bool
            {
                if (substr_count($this->query,'?')!==count($params??[])) throw new LogicException('Wrong binding count');
                $this->rows=$this->fixture->source($this->query,$params??[]);
                return true;
            }
            public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0): mixed
            { return array_shift($this->rows)??false; }
            public function fetchColumn(int $column=0): mixed { return array_values($this->rows[0]??[])[$column]??false; }
            public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array
            { return $mode===PDO::FETCH_COLUMN ? array_map(static fn($v)=>array_values($v)[0],$this->rows) : $this->rows; }
        };
    }
    public function source(string $q,array $v): array
    {
        $id=(int)($v[0]??0);
        if (str_starts_with($q,'INSERT INTO security_audit(')) {
            $this->audits[]=[$v[1],$v[2],$v[4],json_decode($v[7],true)['cases']??null];
            return [];
        }
        if (str_contains($q,'SELECT r.name FROM security_roles'))return [['clerk']];
        if (str_contains($q,'FROM users u JOIN security_accounts')) return [['active'=>1]];
        if (str_starts_with($q,'SELECT DISTINCT p.code')) return $this->allowed?[['bookings.manage']]:[];
        if (str_contains($q,'information_schema.tables')) return str_contains($q,'hr_staff')?[]:[[1]];
        if (str_starts_with($q,'SELECT id FROM finance_schema') || str_starts_with($q,'SELECT version FROM stay_schema')) return [[1]];
        if (str_contains($q,"kind='si_reported'")) return array_values(array_filter($this->issues,fn($r)=>!$v||$r['extra_id']==$id));
        if (str_contains($q,"kind IN ('si_completed','si_corrected')")) {
            return array_values(array_filter($this->history,fn($r)=>in_array($r['target_id'],$v)));
        }
        if (str_starts_with($q,'SELECT id FROM rooms')) return array_map(static fn($r)=>[$r],array_reverse(array_keys($this->rooms)));
        if (str_contains($q,'FROM security_user_roles ur JOIN security_roles')) return [[1]];
        if (str_contains($q,'latest ON latest.id=e.id') && str_contains($q,'WHERE e.actor_id=? ORDER BY e.id')) {
            return $id===5?[[21]]:[];
        }
        if (str_starts_with($q,'SELECT r.*,')) {
            return [['id'=>1,'type'=>'Standard','status'=>'vacant','ready_state'=>'ready','booking_id'=>null,'blocked'=>0],
                ['id'=>2,'type'=>'Standard','status'=>'vacant','ready_state'=>'ready','booking_id'=>null,'blocked'=>0],
                ['id'=>3,'type'=>'Standard','status'=>'vacant','ready_state'=>'ready','booking_id'=>null,'blocked'=>1]];
        }
        if (str_contains($q,'WHERE r.id IN')) {
            $rows=[];
            foreach($v as $room)if(isset($this->rooms[$room]))$rows[]=$this->rooms[$room]+['occupied'=>(int)($room===2),'blocked'=>(int)($room===3)];
            return $rows;
        }
        if (str_contains($q,'room_id,MAX(id) latest'))return [['room_id'=>'1','latest'=>21]];
        if (str_starts_with($q,'SELECT room_id,id,status,')) {
            $groups=str_contains($q,'FROM bookings')?$this->bookings:$this->faults;
            $rows=[];
            foreach($v as $room)foreach($groups[$room]??[] as $row)$rows[]=['room_id'=>$room]+$row;
            return $rows;
        }
        if (str_contains($q,'WHERE e.id IN'))return array_values($this->attempts);
        if (str_contains($q,"e.target_type='housekeeping' AND e.target_id IN"))return array_merge(...array_values($this->actions));
        if (str_starts_with($q,'SELECT r.id,r.name')) return isset($this->rooms[$id])?[$this->rooms[$id]]:[];
        if (str_starts_with($q,'SELECT b.id FROM bookings')) return $id===2?[[11]]:[];
        if (str_starts_with($q,'SELECT id FROM stay_faults')) return $id===3?[[41]]:[];
        if (str_starts_with($q,'SELECT id,status,checkin_at')) return $this->bookings[$id]??[];
        if (str_starts_with($q,'SELECT id,status,repair_at')) return $this->faults[$id]??[];
        if (str_starts_with($q,'SELECT DISTINCT b.id,b.guest_name'))return array_values($this->stays);
        if (str_starts_with($q,'SELECT b.id,b.checkin_at,b.checkout_at,b.rate_per_night,e.report_id')) {
            if (!str_contains($q,'JOIN rooms r ON r.id=b.room_id') || !str_contains($q,'u.id IS NOT NULL')) {
                throw new LogicException('Missing original room or staff association');
            }
            return array_values($this->stays);
        }
        if (str_starts_with($q,'SELECT id,payload FROM finance_events WHERE id IN'))return array_values($this->reports);
        if (str_contains($q,"e.target_type='departure_incident' AND e.target_id IN"))return array_merge(...array_values($this->decisions));
        if (str_contains($q,"e.target_type='departure_incident' AND e.target_id=?"))return $this->decisions[$id]??[];
        if (str_contains($q,"WHERE e.kind='departure_reported' AND e.target_type='booking' AND e.target_id=?"))return [$this->reports[$id]];
        if (str_starts_with($q,'SELECT * FROM bookings WHERE id=?'))return [$this->stays[$id]];
        if (str_starts_with($q,'SELECT * FROM stay_details')) { $this->billed[]=$id;return []; }
        if (str_contains($q,'FROM booking_extras') || str_starts_with($q,'SELECT COALESCE(SUM(amount_minor)')) return [[0]];
        if (str_starts_with($q,'SELECT amount FROM payments')) return $id===2?[['amount'=>'100.00']]:[];
        if (str_contains($q,'FROM stay_departures') || str_contains($q,'FROM stay_checkout_approvals') || str_contains($q,"kind='gc_posted'"))return [];
        if (str_contains($q,"kind='departure_reported'")) return [];
        if (str_starts_with($q,"SELECT id FROM finance_events WHERE target_type='housekeeping'")) {
            if (str_contains($q,'LIMIT 51'))return [[21]];
            return $id===1?[[21]]:[];
        }
        if (str_contains($q,"WHERE e.id=? AND e.kind='hk_started'")) return [$this->attempts[$id]];
        if (str_contains($q,"WHERE e.target_type='housekeeping' AND e.target_id=?")) return $this->actions[$id]??[];
        throw new LogicException('Unrecognised read '.substr($q,0,65));
    }
}
$db=new OperationalDb();
$repo=new AccessRepository($db);
$access=new AccessService($repo,'test','cli','synthetic');
$db->issues=[
    ['id'=>10,'extra_id'=>'1','payload'=>'{"extra_id":1,"qty":400,"position":"held"}'],
    ['id'=>11,'extra_id'=>'2','payload'=>'{"extra_id":2,"qty":300,"position":"gone"}'],
    ['id'=>12,'extra_id'=>'1','payload'=>'{"extra_id":1,"qty":200,"position":"counted"}'],
    ['id'=>13,'extra_id'=>'2','payload'=>'{"extra_id":2,"qty":50,"position":"held"}'],
];
$db->history=[
    ['id'=>41,'target_id'=>'10','kind'=>'si_corrected','payload'=>'{"qty_before":400,"qty_after":175}'],
    ['id'=>42,'target_id'=>'11','kind'=>'si_completed','payload'=>'{}'],
];
$hold=StockAvailability::hold($repo,1);
operationalCheck($hold===['held'=>175,'issues'=>[10=>175],'token'=>hash('sha256','[[10,175,"held",0],[12,200,"counted",0]]')],
    'Corrected holds, counted exclusions and original state token');
operationalCheck(StockAvailability::hold($repo,2)['held']===50,'Completed issue releases only its own hold');
$db->calls=0;
operationalCheck(StockAvailability::heldByItem($repo)===[1=>175,2=>50] && $db->calls===2,'One group of stock cases uses two reads');
operationalCheck(StockAvailability::heldByItem($repo,[2])===[2=>50],'Untracked items do not enter stock options');
$db->history[]=['id'=>43,'target_id'=>'11','kind'=>'si_completed','payload'=>'{}'];
try { StockAvailability::heldByItem($repo);throw new LogicException('Expected duplicate refusal'); }
catch (RuntimeException $error) { operationalCheck(str_contains($error->getMessage(),'Duplicate'),'Duplicate disposition refused'); }
array_pop($db->history);

$hk=new HousekeepingService($access,'2026-12-17 09:00:00');
foreach ([1=>['dirty','awaiting_inspection'],2=>['occupied','ready'],3=>['maintenance','blocked']] as $id=>[$status,$ready]) {
    $db->rooms[$id]=['id'=>$id,'name'=>'Room '.$id,'type'=>'Standard','status'=>$status,'ready_state'=>$ready];
}
$db->bookings=[1=>[['id'=>8,'status'=>'checked_out','checkin_at'=>'2026-12-14 08:00:00','checkout_at'=>'2026-12-16 09:00:00']],
    2=>[['id'=>11,'status'=>'active','checkin_at'=>'2026-12-17 06:00:00','checkout_at'=>null]]];
$db->faults=[3=>[['id'=>41,'status'=>'open','repair_at'=>null,'closed_at'=>null]]];
$room=$hk->room(1,1);
$db->attempts=[21=>['id'=>21,'actor_id'=>5,'kind'=>'hk_started','payload'=>json_encode(['room_id'=>1,'cycle'=>$room['facts']['cycle']])]];
$db->actions=[21=>[['id'=>22,'target_id'=>'21','kind'=>'hk_completed','payload'=>'{"done":["towels"],"comment":""}']]];
$attempt=$hk->detail(1,21);
operationalCheck($attempt['valid'] && $attempt['status']==='inspection','Current cycle remains eligible for inspection');
$expected=['rows'=>[$hk->room(1,3)+['attempt'=>null],$hk->room(1,2)+['attempt'=>null],$room+['attempt'=>$attempt]],'next'=>0];
$db->calls=0;
operationalCheck($hk->board(1)===$expected,'Housekeeping board order, flags, hashes and attempt history match individual reads');
$pageCalls=$db->calls;
operationalCheck($hk->history(1)===['rows'=>[$attempt],'next'=>0],'History and authorized individual attempts agree');
operationalCheck($hk->tasks(5)===[$attempt] && $hk->tasks(1)===[],'Current cleaning task remains scoped to its actor');
$db->reading=false;
$db->calls=0;
operationalCheck($hk->board(1)===$expected && $db->calls>$pageCalls,'Transaction page reduces reads and standalone fallback agrees');
$db->reading=true;
foreach(range(4,51) as $id)$db->rooms[$id]=['id'=>$id]+$db->rooms[2];
$db->calls=0;
$page=$hk->board(1);
operationalCheck(count($page['rows'])===50 && $page['next']===2 && $db->calls<=$pageCalls,'Room board query count stays bounded for a full page');
$db->allowed=false;
try { $hk->board(1);throw new LogicException('Expected access refusal'); }
catch (PermissionDenied) { operationalCheck(true,'Ineligible actor receives no housekeeping page'); }

$db->allowed=true;
$stays=new StayService($access,'2026-12-17 09:00:00');
$board=$stays->roomBoard(1);
operationalCheck(array_column($board,'blocked')===[false,false,1],'Room board retains exact vacancy and safety flags');
foreach(range(5,1) as $id){
    $db->stays[$id]=['id'=>$id,'report_id'=>100+$id,'guest_name'=>'Fixture '.$id,'rate_per_night'=>'100.00',
        'checkin_at'=>'2026-12-16 08:00:00','checkout_at'=>'2026-12-16 10:00:00'];
    $db->reports[$id]=['id'=>100+$id,'payload'=>'{"room_cleared":true,"actual_departed_at":null,"snapshot":{"room":10000,"extras":0,"nights":1}}'];
    if ($id!==1)$db->decisions[100+$id]=[['target_id'=>(string)(100+$id),'payload'=>'{}',
        'kind'=>match($id){3=>'departure_retracted',5=>'departure_disputed',default=>'departure_confirmed'}]];
}
$full=$stays->departureCases(1);
$open=array_values(array_filter($full,static fn($r)=>!$r['resolved']));
operationalCheck(array_column($open,'id')===[5,4,1],'Reference report includes disputed, unpaid confirmed and pending cases');
$db->billed=[];
operationalCheck($stays->unresolvedDepartureCount(1)===count($open) && $db->billed===[4,2],
    'Count agrees with full detail and bills only confirmed secured stays');
$tasks=array_map(static fn($r)=>['id'=>$r['id'],'guest_name'=>$r['guest_name'],'resolved'=>false,
    'case'=>['status'=>$r['case']['status']],'bill'=>['provisional'=>$r['bill']['provisional']]],$open);
operationalCheck($stays->departureTaskRows(1)===$tasks,'Handover rows preserve order, evidence and provisional status');
operationalCheck($db->audits===array_fill(0,3,['stay.departure_cases_viewed','booking','succeeded',5]),
    'Full, count and handover views retain the same audit and original total');
