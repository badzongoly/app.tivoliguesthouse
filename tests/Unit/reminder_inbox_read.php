<?php
declare(strict_types=1);

use Tivoli\Infrastructure\ResetEnvelope;
use Tivoli\Repository\AccessRepository;
use Tivoli\Service\AccessService;
use Tivoli\Service\ReminderService;

// Synthetic encrypted notices. No site bootstrap, delivery, callback, or database connection.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function inboxCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}
final class InboxStatement extends PDOStatement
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

final class InboxFixture extends PDO
{
    public array $events=[];
    public bool $revoked=false, $write=false;
    public int $cash=0,$states=0,$queries=0;
    public function __construct() {}
    public function inTransaction(): bool { return false; }
    public function prepare(string $sql, array $options=[]): PDOStatement|false
    {
        ++$this->queries;
        if (!str_starts_with($sql,'SELECT ') || str_contains($sql,'FOR UPDATE')) {
            $this->write=true;
            throw new LogicException('Unexpected mutation.');
        }
        return new InboxStatement(function (array $p) use ($sql): array {
            if (str_contains($sql,'FROM users u JOIN security_accounts')) {
                return [['active'=>1,'must_change_password'=>$this->revoked]];
            }
            if (str_starts_with($sql,'SELECT DISTINCT p.code')) return [['reports.view'],['bookings.manage']];
            if (str_contains($sql,'FROM security_user_roles') || str_contains($sql,'finance_schema')) return [[1]];
            if (str_contains($sql,'FROM payments p LEFT JOIN stay_receipts')) {
                ++$this->cash;
                $rows=[];
                for ($i=1;$i<=261;++$i) $rows[]=['id'=>$i,'amount'=>'5.01','method'=>'cash',
                    'actor_id'=>$i===261 ? 17 : 23,'created_at'=>'2028-04-04 10:00:00','actor_name'=>'PRIVATE',
                    'guest_name'=>'PRIVATE','room_name'=>'PRIVATE'];
                return $rows;
            }
            if (str_contains($sql,'FROM finance_events WHERE target_type=?')) {
                $rows=$this->events[$p[0]] ?? [];
                if (isset($p[1])) {
                    if ($p[0]!=='n_heartbeat') ++$this->states;
                    return array_values(array_filter(array_reverse($rows),static fn($e)=>$e['target_id']===$p[1]));
                }
                return $rows;
            }
            if (str_contains($sql,"target_type IN ('n_ping','n_read')")) {
                ++$this->states;
                $rows=[];
                foreach (['n_ping','n_read'] as $type) foreach ($this->events[$type] as $e) {
                    if (in_array($e['target_id'],$p,true)) $rows[$type.':'.$e['target_id']]=$e;
                }
                return array_values($rows);
            }
            return [];
        });
    }
}
putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$db=new InboxFixture();
$key=bin2hex(random_bytes(32));
$access=new AccessService(new AccessRepository($db),'synthetic','cli','synthetic');
$service=new ReminderService($access,'2028-04-05 10:00:00',['audit_key'=>$key]);
$append=static function (int $id,string $type,string $target,array $data) use ($db,$key): void {
    $payload=ResetEnvelope::encode($data,hash_hmac('sha256','notification-journal-v1',$key));
    $db->events[$type][]=['id'=>$id,'actor_id'=>17,'kind'=>'nt_'.substr($type,2),'target_type'=>$type,'target_id'=>$target,
        'created_at'=>$id>500 ? '2028-04-05 09:00:00' : '2028-04-04 09:00:00',
        'payload'=>json_encode(['version'=>1,'envelope'=>$payload],JSON_THROW_ON_ERROR)];
};
for ($id=1;$id<=261;++$id) $append($id,'n_notice',(string)$id,['recipient'=>23,'source'=>'cash:'.$id,'episode'=>'synthetic']);
$append(262,'n_notice','262',['recipient'=>17,'source'=>'cash:2','episode'=>'PRIVATE']);
$append(263,'n_notice','263',['recipient'=>23,'source'=>'cash:1','episode'=>'synthetic']);
$append(264,'n_notice','264',['recipient'=>23,'source'=>'payroll:1','episode'=>'synthetic']);
$append(501,'n_ping','2',['slot'=>'2028-04-04']);
$append(502,'n_read','2',['cursor'=>501]);
$append(503,'n_ping','2',['slot'=>'2028-04-05']);
$append(504,'n_read','3',['cursor'=>1]);
$append(505,'n_read','3',['cursor'=>3]);
$append(506,'n_read','263',['cursor'=>263]);
$result=$service->inbox(23);
$ids=array_column($result['rows'],'id');
$rows=array_column($result['rows'],null,'id');
inboxCheck($ids===[263,...range(260,2)] && !$result['unavailable'] && !$result['limited'] && !$result['remaining'],
    'All current authorized sources appear once in newest notice order');
inboxCheck(!$rows[3]['unread'] && !$rows[263]['unread'] && $rows[2]['unread']
    && $rows[2]['last_reminded_at']==='2028-04-05 09:00:00' && $rows[3]['last_reminded_at']===$rows[3]['created_at'],
    'Latest cursor, new pings, and original notice times remain distinct');
inboxCheck($db->cash===1 && !str_contains(json_encode($result,JSON_THROW_ON_ERROR),'PRIVATE'),
    'One cash projection serves all staff notices without exposing private details');
inboxCheck($service->sources->cashRecipients(17,'cash:2')===[23] && $service->sources->cashRecipients(17,'cash:261')===[17]
    && !$service->sources->cashRecipients(17,'cash:02') && $db->cash===1,'Only the exact receipt ID routes to its current holders');
$history=$service->inbox(23,true);
inboxCheck(array_column($history['rows'],'id')===[261] && $db->cash===2,'History rechecks the current source and resets cached positions');
inboxCheck($db->states===3,'Visible notices use bounded latest-state lookups across both pages');
$db->revoked=true;
try {
    $service->inbox(23);
    throw new LogicException('Inactive staff accepted.');
} catch (Tivoli\Security\PermissionDenied) {}
$db->revoked=false;
$db->events['n_notice'][261]['payload']='{}';
try {
    $service->inbox(23);
    throw new LogicException('Corrupt envelope accepted.');
} catch (RuntimeException) {}
inboxCheck(!$db->write,'Account restrictions and malformed envelopes fail closed with no writes');
