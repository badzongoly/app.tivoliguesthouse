<?php
declare(strict_types=1);

// Offline only. Exercise the real privilege checks and projection using synthetic statement results.
if (PHP_SAPI!=='cli') exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';

use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceJournal;

final class JournalStatement extends PDOStatement
{
    private array $rows=[];
    private int $offset=0;
    public function __construct(private JournalFixture $fixture,private string $sql) {}
    public function execute(?array $params=null): bool {
        $this->offset=0;
        $this->rows=$this->fixture->source($this->sql,$params??[]);
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0): mixed {
        return $this->rows[$this->offset++]??false;
    }
    public function fetchColumn(int $column=0): mixed { return $this->rows[0][$column]??false; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
        return $mode===PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
}

final class JournalFixture extends PDO
{
    public bool $transaction=true;
    public array $events=[], $scans=[], $audits=[];
    public function __construct() {}
    public function inTransaction(): bool { return $this->transaction; }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return new JournalStatement($this,$query);
    }
    public function source(string $sql,array $values): array {
        if (substr_count($sql,'?')!==count($values)) throw new LogicException('Parameter mismatch');
        $actor=(int)($values[0]??0);
        if (str_contains($sql,'FROM users u JOIN security_accounts')) return [['id'=>$actor,'active'=>$actor!==6]];
        if (str_starts_with($sql,'SELECT DISTINCT p.code')) {
            $grants=match($actor) {
                1,3,4=>['reports.view','hr.salary'],
                2,6=>['reports.view'],
                5=>['bookings.manage'],
                default=>[]
            };
            return array_map(static fn($v)=>[$v],$grants);
        }
        $admin=in_array($actor,[1,2,3,5,6],true);
        if (str_starts_with($sql,'SELECT 1 FROM security_user_roles')) return $admin?[[1]]:[];
        if (str_starts_with($sql,'SELECT r.name FROM security_roles')) return [[$admin?'admin':'clerk']];
        if (str_contains($sql,'information_schema.tables') || str_starts_with($sql,'SELECT id FROM finance_schema')) return [[1]];
        if (str_starts_with($sql,'INSERT INTO security_audit')) {
            $this->audits[]=[$actor,$values[1],$values[4]];
            return [];
        }
        if (str_starts_with($sql,'SELECT f.') && str_contains($sql,'FROM finance_events f JOIN users u')
            && str_contains($sql,'ORDER BY f.id') && !str_contains($sql,'FOR UPDATE')) {
            $last=$values[0]??null;
            $this->scans[]=$last;
            $rows=[];
            foreach ($this->events as $row) {
                if ($last!==null && $row['id']<=$last) continue;
                $rows[]=$row;
                if (str_contains($sql,'LIMIT 512') && count($rows)===512) break;
            }
            return $rows;
        }
        throw new LogicException('Unexpected finance statement');
    }
}

function journalRow(int $id,string $kind,string $type,int|string $target=0,int $actor=1,array $data=[]): array
{
    return ['id'=>$id,'kind'=>$kind,'target_type'=>$type,'target_id'=>(string)$target,
        'actor_id'=>$actor,'actor_name'=>'Synthetic staff','created_at'=>'2026-12-17 07:10:00',
        'effective_date'=>'2026-12-17','amount_minor'=>'12345','payload'=>json_encode($data,JSON_THROW_ON_ERROR)];
}
function journalCheck(bool $ok,string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException('Failed '.$label);
    ++$checks;
}
$binding=getenv('TIVOLI_FINANCE_OWNER_USER_ID');
putenv('TIVOLI_FINANCE_OWNER_USER_ID=1');
$checks=0;
try {
    $db=new JournalFixture();
    $access=new AccessService(new AccessRepository($db),'test','cli','synthetic');
    $read=static function(int $actor,string $page='activity',int $number=1,string $form='',int $selected=0) use ($access) {
        $rows=$pager=[];
        $journal=FinanceJournal::forPage($access,$actor,$page,$form,$selected,$number,$rows,$pager);
        return [array_column($rows,null,'id'),$pager,$journal];
    };
    $payroll=['evidence'=>'PRIVATE_PAYROLL'];
    $payment=['method'=>'cash','cash_funding'=>'separate_from_full_sales_deposit','reference'=>'PRIVATE_PAYOUT'];
    $db->events=[
        journalRow(1,'payroll_requested','staff',71,4,$payroll),
        journalRow(2,'request_approved','request',1,1,$payroll),
        journalRow(3,'cost_paid','request',1,1,$payroll),
        journalRow(4,'late_posting','payout',3,1,$payroll),
        journalRow(5,'payroll_adjustment','payroll',1,1,$payroll),
        journalRow(6,'provider_requested','provider','service',4,['payee'=>'Synthetic provider']),
        journalRow(7,'request_approved','request',6),
        journalRow(8,'cost_paid','request',6,1,['provider_source_id'=>6]+$payment),
        journalRow(9,'provider_requested','provider','service',5),
        journalRow(10,'request_rejected','request',9),
        journalRow(11,'income_recorded','income','activity',5),
        journalRow(12,'income_recorded','income','activity',4),
        journalRow(13,'income_completed','income',12),
        journalRow(14,'income_completed','income',11),
        journalRow(15,'deposit_recorded','wallet','business',4),
        journalRow(16,'deposit_confirmed','deposit',15),
        journalRow(17,'deposit_recorded','wallet','business',5),
        journalRow(18,'deposit_confirmed','deposit',17),
        journalRow(19,'day_closed','day',0,1,['snapshot'=>['profit'=>500,'stock_costing'=>'PRIVATE_COSTING']]),
        journalRow(20,'period_locked','period',0,1,['workflow'=>'weekly_reconciliation']),
        journalRow(21,'week_case_resolved','period'),
        journalRow(22,'purchase_posted','purchase'),
        journalRow(23,'cost_paid','expense',41,1,['purchase_id'=>22]+$payment),
        journalRow(24,'cash_transfer_sent','handover'),
        journalRow(25,'rc_posted','receipt_correction'),
        journalRow(26,'cd_reported','cash_discrepancy'),
        journalRow(27,'ra_wallet_out','payment'),
        journalRow(28,'gc_posted','booking'),
        journalRow(29,'pc_posted','provider'),
        journalRow(30,'expense_adjusted','expense_correction'),
        journalRow(31,'payroll_recorded','payroll'),
        journalRow(32,'inventory_recorded','inventory_cost'),
        journalRow(33,'count_started','stock_count'),
        journalRow(34,'hk_started','housekeeping')
    ];
    [$owner,,$journal]=$read(1);
    journalCheck(array_keys($owner)===[1,2,3,4,...range(6,24),32,33,34],'Owner exclusions');
    journalCheck($owner[8]['data']['reference']==='PRIVATE_PAYOUT' && $owner[19]['data']['snapshot']['stock_costing']==='PRIVATE_COSTING',
        'Original authorized evidence retained');
    $movements=$journal->events($access);
    journalCheck(array_column($movements,'id')===[2,3,7,8,...range(11,18),23,24,26,27]
        && $movements===FinanceJournal::movements($access->repo) && $movements[1]['amount_minor']===12345,
        'Complete ordered movements with exact minor units independent of the display filter');
    [$limited]=$read(2);
    journalCheck(array_keys($limited)===[...range(6,19),23] && !str_contains(serialize($limited),'PRIVATE_'),
        'Payroll request, review, payment, linked evidence and owner details removed');
    journalCheck($limited[19]['data']===['snapshot'=>['profit'=>500]] && !array_column($limited,'payload'),
        'Stock costing redaction retains public snapshot with no raw payload');
    foreach ([8=>'provider_source_id',23=>'purchase_id'] as $id=>$field) {
        $data=$limited[$id]['data'];
        journalCheck(array_keys($data)===[$field,'method','cash_funding','private_details']
            && $data[$field]===($id===8?6:22) && $data['method']==='cash'
            && $data['cash_funding']===$payment['cash_funding'],'Restricted payout evidence allowlist');
    }
    [$salary]=$read(3);
    journalCheck(array_keys($salary)===[1,2,3,4,...range(6,19),23] && $salary[4]['data']===$payroll
        && !str_contains(serialize($salary),'PRIVATE_PAYOUT'),'Salary privilege does not confer owner rights');
    journalCheck(array_keys($read(4,'providers')[0])===[6,7,8] && array_keys($read(4,'income')[0])===[12,13]
        && array_keys($read(4,'deposits')[0])===[15],'Delegated staff see only their own roots and authorized decisions');
    journalCheck(array_keys($read(5,'providers')[0])===[9,10],'Admin role without reports remains restricted');
    journalCheck(array_keys($read(4,'overview',1,'request_review',7)[0])===[7]
        && !$read(4,'overview',1,'request_review',9)[0] && !$read(2,'overview',1,'pay_cost',3)[0],
        'Form selection does not bypass ownership or payroll restrictions');
    $before=count($db->scans);
    foreach ([[2,'payroll'],[4,'activity'],[5,'activity'],[6,'deposits'],[7,'overview']] as [$actor,$tab]) {
        $denied=false;
        try { $read($actor,$tab); } catch (PermissionDenied) { $denied=true; }
        journalCheck($denied && count($db->scans)===$before && end($db->audits)===[$actor,'finance.access_denied','denied'],
            'Unauthorized page audited before any journal scan');
    }
    $db->transaction=false;
    foreach ([fn()=>$read(1),fn()=>$journal->events($access)] as $attempt) {
        $blocked=false;
        try { $attempt(); } catch (RuntimeException $e) { $blocked=str_contains($e->getMessage(),'snapshot'); }
        journalCheck($blocked && count($db->scans)===$before,'No journal access outside transaction');
    }
    $db->transaction=true;
    $db->events=[journalRow(1,'payroll_requested','staff',71,1,$payroll)];
    for ($i=2;$i<=512;++$i) $db->events[]=journalRow($i,'gc_posted','booking');
    $db->events[]=journalRow(513,'request_approved','request',1,1,$payroll);
    $db->events[]=journalRow(514,'cost_paid','request',1,1,$payroll);
    $db->events[]=journalRow(515,'late_posting','payout',514,1,$payroll);
    for ($i=516;$i<=618;++$i) $db->events[]=journalRow($i,'provider_requested','provider','service');
    $db->scans=[];
    $all=[];
    foreach ([1=>range(569,618),2=>range(519,568),3=>range(516,518)] as $number=>$expected) {
        [$rows,$pager]=$read(2,'activity',$number);
        journalCheck(array_keys($rows)===$expected && $pager===['count'=>103,'pages'=>3,'current'=>$number],
            'Authorized activity slice and total');
        array_push($all,...array_reverse(array_keys($rows)));
    }
    journalCheck($all===range(618,516) && $db->scans===[null,512,null,512,null,512],
        'Descending history has no gaps or duplicate records across scan and display boundaries');
    [$older,$pager]=$read(2,'activity',1,'request_review',516);
    journalCheck($pager['current']===3 && isset($older[516]),'Authorized older source retained for its form');
    [$private,$pager]=$read(2,'activity',1,'pay_cost',514);
    journalCheck($pager['current']===1 && array_keys($private)===range(569,618),'Hidden selection cannot change the visible page');
    journalCheck(isset($read(3,'activity',1,'pay_cost',514)[0][514]),'Authorized payroll evidence remains reachable across scan pages');
    journalCheck($read(2,'activity',-1)[1]['current']===1 && $read(2,'activity',9999)[1]['current']===3,'Clamp activity range');

    // Even an excluded event on the final scan page must invalidate the entire result.
    $db->events[]=array_replace(journalRow(619,'gc_posted','booking'),['payload'=>'{']);
    $rows=$pager=[];
    $failed=false;
    try { FinanceJournal::forPage($access,2,'activity','',0,1,$rows,$pager); }
    catch (JsonException) { $failed=true; }
    journalCheck($failed && !$rows && !$pager,'Corruption never returns partial evidence');
    $db->events=[];
    journalCheck($read(2)[1]===['count'=>0,'pages'=>1,'current'=>1],'Empty authorized register');
    foreach ([-1,0,1] as $i) $db->events[]=journalRow($i,'income_recorded','income');
    journalCheck(array_keys($read(1)[0])===[-1,0,1],'First page retains all signed historical identities');
} finally {
    putenv($binding===false?'TIVOLI_FINANCE_OWNER_USER_ID':'TIVOLI_FINANCE_OWNER_USER_ID='.$binding);
}
echo "TOTAL $checks finance journal assertions passed\n";
