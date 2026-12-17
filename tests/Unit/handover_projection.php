<?php
declare(strict_types=1);

use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\HandoverService;

if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function handoverCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}
final class HandoverStatement extends PDOStatement
{
    private array $rows=[];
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

final class HandoverFixture extends PDO
{
    public array $roots=[], $history=[], $views=[];
    public int $calls=0;
    public function __construct() {}
    public function prepare(string $sql, array $options=[]): PDOStatement|false
    {
        if (!str_starts_with($sql,'SELECT ') || str_contains($sql,'FOR UPDATE')) throw new LogicException('Unexpected mutation.');
        ++$this->calls;
        return new HandoverStatement(function (array $p) use ($sql): array {
            if (str_contains($sql,'FROM users u JOIN security_accounts')) return [['active'=>1]];
            if (str_starts_with($sql,'SELECT DISTINCT p.code')) return [['reports.view'],['bookings.manage']];
            if (str_contains($sql,'FROM security_user_roles') || str_contains($sql,'finance_schema')) return [[1]];
            if (str_contains($sql,"table_name='hr_staff'")) return [];
            if (str_starts_with($sql,'SELECT name FROM users')) return [['User '.$p[0]]];
            if (str_starts_with($sql,'SELECT id,name FROM users')) {
                return array_map(static fn($id)=>['id'=>$id,'name'=>'User '.$id],$p);
            }
            if (str_contains($sql,"kind='ra_cash_view'")) {
                return array_values(array_intersect_key($this->views,array_flip($p)));
            }
            if (str_contains($sql,"'handover_acknowledged'")) {
                $rows=[];
                foreach ($p as $id) array_push($rows,...($this->history[$id] ?? []));
                return $rows;
            }
            if (str_starts_with($sql,'SELECT e.*,u.name actor_name')) {
                return array_values(array_intersect_key($this->roots,array_flip($p)));
            }
            if (str_contains($sql,"'handover_submitted'")) {
                $ids=array_reverse(array_keys($this->roots));
                if (str_contains($sql,'e.id<?')) $ids=array_filter($ids,static fn($id)=>$id<$p[0]);
                if (str_contains($sql,'LIMIT 51')) $ids=array_slice($ids,0,51);
                return array_map(static fn($id)=>[$id],$ids);
            }
            throw new LogicException('Unexpected lookup.');
        });
    }
}
putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$db=new HandoverFixture();
$service=new HandoverService(new AccessService(new AccessRepository($db),'synthetic','cli','synthetic'),'2028-04-04 10:00:00');
$event=static fn(int $id,string $kind,int $target,array $data,int $amount=0)=>[
    'id'=>$id,'target_type'=>'handover','target_id'=>(string)$target,'kind'=>$kind,'amount_minor'=>$amount,
    'created_at'=>'2028-04-03 10:00:00','actor_id'=>21,'actor_name'=>'User 21','payload'=>json_encode($data,JSON_THROW_ON_ERROR),
];
for ($id=1;$id<=130;++$id) {
    $db->roots[$id]=$event($id,'handover_submitted',0,['recipient_id'=>23,'snapshot'=>['section'=>'Original']]);
    if ($id%2===0) $db->history[$id]=[$event(200+$id,'handover_acknowledged',$id,['discrepancy'=>$id%4===0])];
}
$db->history[128][]=$event(400,'handover_reviewed',128,['note'=>'Reviewed']);
$db->roots[129]=$event(129,'cash_transfer_sent',0,['recipient_id'=>23,'allocations'=>[1=>1400]],1400);
$db->history[129]=[$event(401,'cash_transfer_disputed',129,[]),$event(402,'cd_acknowledged',129,['allocations'=>[1=>700]],700)];
$db->views[129]=$event(403,'ra_cash_view',129,['data'=>['allocations'=>[2=>1400]]]);
$db->views[402]=$event(404,'ra_cash_view',402,['data'=>['allocations'=>[2=>700]]]);
$db->roots[127]=$event(127,'cash_transfer_sent',0,['recipient_id'=>23,'allocations'=>[3=>800]],800);
$db->history[127]=[$event(405,'cd_cash_returned',127,['allocations'=>[3=>800]],800)];
$expected=[];
foreach (array_reverse(array_keys($db->roots)) as $id) $expected[]=$service->detail(17,$id);
$open=array_values(array_filter($expected,static fn($row)=>!in_array($row['status'],['acknowledged','resolved_returned'],true)));
$db->calls=0;
$attention=$service->attention(17);
handoverCheck($attention['rows']===$open && $attention['cash']===1 && array_sum(array_intersect_key($attention,
    ['pending'=>1,'exceptions'=>1,'cash'=>1]))===count($open),'Attention matches each source, including returned, disputed and partially acknowledged cash');
handoverCheck($attention['rows'][0]['event']['current_allocations']===[2=>1400] && $attention['rows'][0]['history'][1]['allocation_revision']===404,
    'Current allocation views retain original events and revision tokens');
$page=$service->register(17);
$next=$service->register(17,$page['next']);
handoverCheck($page['rows']===array_slice($expected,0,50) && $next['rows']===array_slice($expected,50,50),
    'Paged register preserves ordering, full evidence and exact versions');
try {
    $service->attention(23);
    throw new LogicException('Non-owner attention accepted.');
} catch (PermissionDenied) {}
try {
    $service->register(44);
    throw new LogicException('Out-of-scope root accepted.');
} catch (PermissionDenied) {}
handoverCheck(true,'Only permitted readers can open the returned records');
handoverCheck($db->calls<250,'Bounded history reads avoid per-record lookups ('.$db->calls.' queries)');
handoverCheck($service->attentionCount(17)===count($open),'Dashboard count matches every outstanding handover');
try {
    $service->attentionCount(23);
    throw new LogicException('Non-owner count accepted.');
} catch (PermissionDenied) {}
$db->history[129][1]['amount_minor']=1401;
try {
    $service->attentionCount(17);
    throw new LogicException('Excess acknowledgement accepted.');
} catch (RuntimeException) {}
handoverCheck(true,'Dashboard counts retain owner authorization and exact cash reconciliation');
