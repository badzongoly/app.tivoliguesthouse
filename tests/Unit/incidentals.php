<?php
declare(strict_types=1);
// Offline checkout decisions. No PDO connection, SQL execution, session, or application configuration.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function access_config(): array { return ['audit_key'=>str_repeat('f',64)]; }
use Tivoli\Service\AccessService;
use Tivoli\Service\StayService;
use Tivoli\Repository\AccessRepository;

putenv('TIVOLI_FINANCE_OWNER_USER_ID=12');
final class IncStatement extends PDOStatement
{
    private array $rows=[];
    public function __construct(private Closure $query) {}
    public function execute(?array $params=null): bool { $this->rows=($this->query)($params??[]);return true; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
        return $mode===PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
    public function fetchColumn(int $column=0): mixed { return $this->rows ? array_values($this->rows[0])[$column] : false; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
        return $this->rows[0] ?? false;
    }
}
final class IncFixture extends PDO
{
    public array $booking=['id'=>1,'room_id'=>2,'status'=>'active','rate_per_night'=>'200.00','checkin_at'=>'2026-12-13 18:01:00','checkout_at'=>null];
    public array $item=['id'=>4,'booking_id'=>1,'status'=>'pending','reason'=>'Synthetic receipt','submitted_by'=>11,
        'description'=>'Synthetic laundry','created_at'=>'2026-12-13 19:01:00','amount_minor'=>3000];
    public array $snapshots=[], $operations=[], $history=[], $approval=[], $checkoutAudit=[];
    public string $room='occupied', $failAction='';
    public bool $incident=false;
    private array $copy=[];

    public function __construct() {}
    public function beginTransaction(): bool {
        $this->copy=get_object_vars($this);
        return true;
    }
    public function commit(): bool { $this->copy=[];return true; }
    public function inTransaction(): bool { return (bool)$this->copy; }
    public function rollBack(): bool {
        foreach ($this->copy as $key=>$value) $this->$key=$value;
        return true;
    }
    public function prepare(string $q,array $options=[]): PDOStatement|false
    {
        return new IncStatement(function($p) use ($q) {
            if (str_contains($q,'FROM users u JOIN security_accounts')) return [['id'=>$p[0],'active'=>1]];
            if (str_starts_with($q,'SELECT DISTINCT p.code')) return [['bookings.manage'],['reports.view']];
            if (str_starts_with($q,'SELECT r.name FROM security_roles')) return [[$p[0]===11?'clerk':'admin']];
            if (str_contains($q,'FROM security_user_roles ur JOIN security_roles')) return $p[0]===11?[]:[[1]];
            if (str_contains($q,'FROM security_state')||str_contains($q,'FROM information_schema.tables')||str_contains($q,'FROM finance_schema')) return [[1]];
            if (str_contains($q,'FROM stay_schema')) return [[2]];
            if (str_starts_with($q,'SELECT b.id FROM bookings')) return [[1]];
            if (str_contains($q,'FROM stay_operations')) return $this->operations[$p[0].$p[1]]??[];
            if (str_contains($q,'FROM stay_checkout_approvals')) return $this->approval;
            if (str_contains($q,'FROM security_audit')) return $this->history;
            if ($this->incident && str_contains($q,"e.kind='departure_reported'")) {
                return [['id'=>88,'payload'=>json_encode(['room_cleared'=>true,'discovered_at'=>'2026-12-14 08:15:00',
                    'actual_departed_at'=>'2026-12-14 08:00:00','snapshot'=>['room'=>20000,'extras'=>0,'nights'=>1]])]];
            }
            if (str_contains($q,'FROM finance_events')||str_contains($q,'FROM stay_departures')
                ||str_contains($q,'FROM stay_details')||str_contains($q,'FROM stay_refunds')) return [];
            if (str_starts_with($q,'SELECT * FROM bookings')) return [$this->booking];
            if (str_starts_with($q,'SELECT * FROM rooms')) return [['id'=>2,'status'=>$this->room]];
            if (str_starts_with($q,'SELECT * FROM stay_room_settings')) return [['room_id'=>2]];
            if (str_contains($q,'FROM booking_extras')) return [['0.00']];
            if (str_contains($q,'FROM stay_incidentals')) {
                if (str_contains($q,"status='approved'")) return [[$this->item['status']==='approved'?3000:0]];
                if (str_contains($q,"status='pending'")) return $this->item['status']==='pending'?[$this->item]:[];
                if (str_contains($q,'WHERE id=')) return $p[0]===4?[$this->item]:[];
            }
            if (str_starts_with($q,'SELECT amount FROM payments')) return [['amount'=>'200.00']];
            if (str_starts_with($q,'UPDATE stay_incidentals SET')) { $this->item['status']=$p[0];return []; }
            if (str_starts_with($q,'UPDATE bookings SET status=')) {
                $this->booking['status']='checked_out';
                $this->booking['checkout_at']=$p[0];
                return [];
            }
            if (str_starts_with($q,'INSERT INTO stay_departures')) { $this->snapshots[]=$p;return []; }
            if (str_starts_with($q,"UPDATE rooms SET status='dirty'")) { $this->room='dirty';return []; }
            if (str_starts_with($q,'INSERT INTO stay_operations')) {
                $this->operations[$p[0].$p[1]]=[['fingerprint'=>$p[2],'result_json'=>$p[3]]];
                return [];
            }
            if (str_starts_with($q,'INSERT INTO security_audit')) {
                if ($p[1]===$this->failAction) throw new RuntimeException('Injected audit fault');
                if ($p[1]==='stay.checkout') $this->checkoutAudit=json_decode($p[7],true,512,JSON_THROW_ON_ERROR);
                if ($p[1]==='stay.incidental_followup') {
                    $this->history[]=['actor_id'=>$p[0],'id'=>count($this->history)+100,'details'=>$p[7],'occurred_at'=>'2026-12-14 09:00:00'];
                }
                return [];
            }
            if (str_starts_with($q,'INSERT IGNORE INTO stay_room_settings')||str_starts_with($q,'UPDATE stay_room_settings')) return [];
            throw new LogicException('Unexpected stub query: '.substr($q,0,85));
        });
    }
}
function fixture(): array {
    $db=new IncFixture();
    $access=new AccessService(new AccessRepository($db),'synthetic','in-memory','fixture');
    return [$db,new StayService($access,'2026-12-14 09:00:00')];
}
function verifyInc(bool $ok,string $label): void {
    global $count;
    if (!$ok) throw new LogicException($label);
    ++$count;
    echo "PASS $label\n";
}
function rejectInc(callable $fn,string $message): void {
    try { $fn(); } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(),$message)) throw $e;
        verifyInc(true,'Denied: '.$message);
        return;
    }
    throw new LogicException('Missing refusal: '.$message);
}
function ikey(): string { return bin2hex(random_bytes(16)); }
$count=0;
$plain=['booking_id'=>'1','expected_balance'=>'0','extras_checked'=>'1','keys_returned'=>'1'];
$decision=['booking_id'=>'1','incidental_id'=>'4','decision'=>'approved'];
[$db,$stay]=fixture();
$stay->execute(12,'review_incidental',$decision,ikey());
verifyInc($stay->bill($db->booking)['balance']===3000,'Approved GHS 30 due on GHS 200 room paid in full');
$debt=['expected_balance'=>'3000']+$plain;
rejectInc(fn()=>$stay->execute(11,'checkout',$debt,ikey()),'Clear all outstanding');
$db->approval=[['id'=>22,'amount_minor'=>3000,'approved_by'=>12]];
$stay->execute(11,'checkout',$debt,ikey());
verifyInc($db->snapshots[0][5]===3000 && $db->checkoutAudit['approval_id']===22,'Owner-authorized debt remains due');
[$db,$stay]=fixture();
$stay->execute(12,'review_incidental',['decision'=>'rejected']+$decision,ikey());
$stay->execute(11,'checkout',$plain,ikey());
verifyInc($db->snapshots[0][3]===0 && $db->snapshots[0][5]===0,'Rejected item adds no debt');

[$db,$stay]=fixture();
$token=StayService::incidentalToken([$db->item]);
$out=['incidental_token'=>$token,'incidental_reason'=>'Awaiting evidence','incidental_ack'=>'1']+$plain;
verifyInc($stay->bill($db->booking)['balance']===0,'Pending item excluded from debt');
rejectInc(fn()=>$stay->execute(11,'checkout',$plain,ikey()),'pending incidentals changed');
rejectInc(fn()=>$stay->execute(11,'checkout',['incidental_reason'=>'  ']+$out,ikey()),'Document the pending');
rejectInc(fn()=>$stay->execute(11,'checkout',['incidental_ack'=>'0']+$out,ikey()),'Document the pending');
rejectInc(fn()=>StayService::incidentalException([['id'=>5]+$db->item],$out),'pending incidentals changed');
rejectInc(fn()=>StayService::incidentalException([],$out),'pending incidentals changed');
$key=ikey();
$db->failAction='stay.checkout';
rejectInc(fn()=>$stay->execute(11,'checkout',$out,$key),'Injected audit fault');
verifyInc(!$db->snapshots && !$db->operations && $db->booking['status']==='active' && $db->room==='occupied','Checkout rolls back on audit failure');
$db->failAction='';
$stay->execute(11,'checkout',$out,$key);
$stay->execute(11,'checkout',$out,$key);
verifyInc(count($db->snapshots)===1 && $db->snapshots[0][3]===0 && $db->snapshots[0][5]===0 && $db->room==='dirty','One frozen departure and dirty room after retry');
verifyInc($db->checkoutAudit['pending_incidental_ids']===[4] && $db->checkoutAudit['owner_followup_required'] && !empty($db->checkoutAudit['incidental_reason_cipher']),'Exception retains protected reason and exact item ID');
verifyInc(!str_contains(json_encode($db->operations),'Awaiting evidence'),'No plaintext exception in replay storage');
rejectInc(fn()=>$stay->execute(12,'review_incidental',$decision,ikey()),'after checkout');
$before=[$db->item,$db->booking,$db->snapshots,$db->room];
$follow=['booking_id'=>'1','incidental_id'=>'4','previous_review'=>'0','incidental_token'=>$token,
    'reason'=>'Awaiting supporting evidence','disposition'=>'follow_up'];
rejectInc(fn()=>$stay->execute(11,'incidental_followup',$follow,ikey()),'designated finance owner');
rejectInc(fn()=>$stay->execute(13,'incidental_followup',$follow,ikey()),'designated finance owner');
rejectInc(fn()=>$stay->execute(12,'incidental_followup',['reason'=>' ']+$follow,ikey()),'Missing, invalid');
rejectInc(fn()=>$stay->execute(12,'incidental_followup',['disposition'=>'approve']+$follow,ikey()),'Choose whether');
$key=ikey();
$db->failAction='stay.incidental_followup';
rejectInc(fn()=>$stay->execute(12,'incidental_followup',$follow,$key),'Injected audit fault');
verifyInc(!$db->history && count($db->operations)===1,'Failed annotation creates no review or replay');
$db->failAction='';
$stay->execute(12,'incidental_followup',$follow,$key);
$stay->execute(12,'incidental_followup',$follow,$key);
verifyInc(count($db->history)===1 && json_decode($db->history[0]['details'],true)['disposition']==='follow_up','One interim review remains open');
verifyInc(!str_contains(json_encode([$db->history,$db->operations]),$follow['reason']),'No plaintext owner evidence in shared audit or replay storage');
rejectInc(fn()=>$stay->execute(12,'incidental_followup',$follow,ikey()),'follow-up changed');
$done=['previous_review'=>'100','disposition'=>'reviewed','reason'=>'Evidence checked']+$follow;
rejectInc(fn()=>$stay->execute(12,'incidental_followup',$done,$key),'different details');
$stay->execute(12,'incidental_followup',$done,ikey());
rejectInc(fn()=>$stay->execute(12,'incidental_followup',$done,ikey()),'already reviewed');
verifyInc(count($db->history)===2 && $before===[$db->item,$db->booking,$db->snapshots,$db->room],'Owner follow-up preserves original event, bill, booking and room');
[$db,$stay]=fixture();
$db->booking['status']='checked_out';
$db->booking['rate_per_night']=null;
$stay->execute(12,'incidental_followup',$follow,ikey());
verifyInc(count($db->history)===1 && !$db->snapshots && $db->item['status']==='pending','Historical annotation invents neither missing rate nor departure snapshot');
[$db,$stay]=fixture();
$db->incident=true;
$preview=$stay->departurePreview(12,1,'2026-12-14 08:00:00');
$confirm=['booking_id'=>'1','actual_departed_at'=>$preview['actual_departed_at'],'review_token'=>$preview['token'],
    'decision'=>'confirm','reason'=>'Reported departure examined'];
rejectInc(fn()=>$stay->execute(12,'review_departure',$confirm,ikey()),'Review pending incidentals');
$stay->execute(12,'review_incidental',$decision,ikey());
verifyInc($stay->bill($db->booking)['balance']===3000 && !$db->snapshots,'Reported departure retains independent review before finalisation');
echo "TOTAL $count offline checkout assertions. No SQL or HTTP executed.\n";
