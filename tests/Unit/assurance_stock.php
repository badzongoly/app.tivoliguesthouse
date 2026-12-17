<?php
declare(strict_types=1);
// Only in-memory fixtures. No application bootstrap or database connection.
if (PHP_SAPI!=='cli') exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';

use Tivoli\Assurance\InvestigationRules;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\StockCountService;
use Tivoli\Service\StockIssueService;

final class StockStatement extends PDOStatement
{
    private array $rows=[];
    public function __construct(private StockFixture $db,private string $sql) {}
    public function execute(?array $params=null): bool {
        $this->rows=$this->db->read($this->sql,$params??[]);
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $orientation=PDO::FETCH_ORI_NEXT,int $offset=0): mixed {
        return array_shift($this->rows)??false;
    }
    public function fetchColumn(int $column=0): mixed { return $this->rows[0][$column]??false; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
        return $mode===PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
}
final class StockFixture extends PDO
{
    public bool $transaction=true,$active=true,$fail=false,$admin=true;
    public int $reads=0,$roots=0,$positions=0;
    public function __construct() {}
    public function inTransaction(): bool { return $this->transaction; }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if (!str_starts_with($query,'SELECT ') || str_contains($query,'FOR UPDATE')) throw new LogicException('Unexpected write');
        return new StockStatement($this,$query);
    }
    public function read(string $q,array $v): array {
        ++$this->reads;
        $id=(int)($v[0]??0);
        if (str_contains($q,'FROM users u JOIN security_accounts')) return [['id'=>$id,'active'=>$this->active]];
        if (str_starts_with($q,'SELECT DISTINCT p.code')) return [['stock.manage'],['reports.view']];
        if (str_contains($q,'FROM security_user_roles ur JOIN security_roles')) return $this->admin?[[1]]:[];
        if (str_contains($q,'information_schema.tables')) return str_contains($q,'hr_staff')?[]:[[1]];
        if (str_starts_with($q,'SELECT id FROM finance_schema')) return [[1]];
        if (str_starts_with($q,'SELECT root.id FROM finance_events root') || str_starts_with($q,'SELECT id FROM finance_events WHERE target_type=')) {
            if (str_contains($q,'actor_id=?') && $id!==4)return [];
            $ids=str_contains($q,"'stock_issue'")?[33,32,31]:[4,3,2,1];
            return array_map(static fn($v)=>[$v],$ids);
        }
        if (str_contains($q,'WHERE e.id IN (') || str_contains($q,'e.target_id IN (')) {
            $rows=[];
            $single=str_replace(['e.id IN (','e.target_id IN ('],['e.id=? ','e.target_id=? '],$q);
            foreach(array_reverse($v) as $key)array_push($rows,...$this->read($single,[$key]));
            return $rows;
        }
        if (str_contains($q,"e.kind='si_reported'")) {
            return [['id'=>$id,'actor_id'=>4,'payload'=>'{"extra_id":10,"qty":400,"count_id":0}']];
        }
        if (str_contains($q,"e.target_type='stock_issue'")) {
            return [['id'=>200+$id,'target_id'=>(string)$id,'kind'=>match($id){
                31=>'si_returned',32=>'si_corrected',default=>'si_approved'},'payload'=>'{"qty_after":100}']];
        }
        if (str_contains($q,"e.kind='count_started'")) {
            ++$this->roots;
            $extra=match($id){5=>11,6=>12,7,8=>13,default=>10};
            $line=['complete'=>$id!==1,'qty'=>850,'window'=>['expected'=>1000,'cursor'=>0,
                'hash'=>$id===4?'invalid':hash('sha256','[]')]];
            return [['id'=>$id,'actor_id'=>4,'created_at'=>'2026-12-10 08:00:00',
                'payload'=>json_encode(['items'=>[$extra=>$line]],JSON_THROW_ON_ERROR)]];
        }
        if (str_contains($q,"e.target_type='stock_count'")) {
            $events=[['id'=>90,'kind'=>'count_submitted','payload'=>'{"reasons":[]}']];
            if ($id===3 || $id===4) $events[]=['id'=>91,'kind'=>$id===3?'count_recount':'count_disputed','payload'=>'{}'];
            foreach($events as &$event)$event['target_id']=(string)$id;
            return $events;
        }
        if (str_contains($q,'FROM extras e')) {
            ++$this->positions;
            if ($this->fail) throw new PDOException('Offline fault');
            return [['tracked'=>$id!==12,'stock_qty'=>$id===11?'11.00':'10.00']];
        }
        if (str_contains($q,'FROM stock_movements')) {
            if ($id===11) return [['id'=>1,'movement_type'=>'adjustment','qty'=>'1.00']];
            return $id===13 ? array_fill(0,129,['id'=>1,'movement_type'=>'in','qty'=>'1.00']) : [];
        }
        if (str_contains($q,"target_type='stock_issue'")) return [];
        throw new LogicException('Unexpected stock query');
    }
}
function checkStock(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$binding=getenv('TIVOLI_FINANCE_OWNER_USER_ID');
putenv('TIVOLI_FINANCE_OWNER_USER_ID=1');
try {
    $db=new StockFixture();
    $now='2026-12-17 08:00:00';
    $stock=new StockCountService(new AccessService(new AccessRepository($db),'test','cli','synthetic'),$now);
    $ids=range(1,8);
    $original=new InvestigationRules($now);
    foreach ($ids as $id) $original->stock($id,$stock->detail(1,$id));
    $baseline=$db->reads;
    $db->positions=$db->reads=0;
    $batch=new InvestigationRules($now);
    $stock->assuranceFindings(1,$ids,$batch);
    $counts=array_count_values(array_column($batch->all(),'rule'));
    checkStock($batch->all()===$original->all() && $counts['stock_variance']===2 && $counts['evidence_gap']===5,
        'Exact findings for blind, submitted, recount, altered, stale and untracked counts');
    checkStock($db->reads<$baseline && $db->positions===5,'Bounded position reuse skips blind lines and excludes large histories');
    $expected=array_map(fn($id)=>$stock->detail(1,$id),[4,3,2,1]);
    $db->positions=0;
    checkStock($stock->register(1)===['rows'=>$expected,'next'=>0] && $db->positions===1,
        'Register keeps exact count rows, masked fields and tokens with one shared position');
    checkStock($stock->attention(1)===['rows'=>$expected,'count'=>4],'Owner attention retains ordered complete comparison evidence');
    $db->positions=0;
    checkStock($stock->attentionCount(1)===4 && $db->positions===0,'Dashboard uses canonical statuses without quantity comparisons');
    try { $stock->attentionCount(4);throw new LogicException('Expected owner check'); }
    catch (PermissionDenied) { checkStock(true,'Dashboard count remains owner only'); }
    $issues=new StockIssueService(new AccessService(new AccessRepository($db),'test','cli','synthetic'),$now);
    $expected=array_map(fn($id)=>$issues->detail(1,$id),[33,32,31]);
    $db->positions=0;
    checkStock($issues->register(1)===['rows'=>$expected,'next'=>0] && $db->positions===1,
        'Issue register matches original full details, corrected quantities, approval and tokens');
    $db->admin=false;
    checkStock($issues->register(2)['rows']===[] && $issues->register(4)['rows']===$expected,'Non-admin issue page stays actor scoped');
    checkStock($stock->register(2)['rows']===[] && $stock->attention(4,true)['count']===4,'Counter-only scope remains separate from owner attention');
    $db->admin=true;
    $db->transaction=false;
    $db->positions=0;
    checkStock($issues->register(1)['rows']===$expected && $db->positions===3,'No shared stock position outside a transaction');
    $db->transaction=true;
    $db->fail=true;
    try { $stock->assuranceFindings(1,[2],new InvestigationRules($now)); throw new LogicException('Missing failure'); }
    catch (PDOException) { checkStock(true,'No stale cache on next call and database errors propagate'); }
    $roots=$db->roots;
    foreach (['wrong owner','inactive','no snapshot'] as $case) {
        $db->active=$case!=='inactive';
        $db->transaction=$case!=='no snapshot';
        $denied=false;
        try { $stock->assuranceFindings($case==='wrong owner'?2:1,[2],new InvestigationRules($now)); }
        catch (PermissionDenied) { $denied=$db->transaction; }
        catch (RuntimeException $error) { $denied=!$db->transaction && str_contains($error->getMessage(),'active assurance snapshot'); }
        checkStock($denied && $db->roots===$roots,$case.' blocks stock data reads');
    }
} finally {
    putenv($binding===false?'TIVOLI_FINANCE_OWNER_USER_ID':'TIVOLI_FINANCE_OWNER_USER_ID='.$binding);
}
