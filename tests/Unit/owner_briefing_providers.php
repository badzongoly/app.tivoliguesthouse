<?php
declare(strict_types=1);

use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\PurchaseCorrectionService;

// Offline comparison with the original provider source. No database or application configuration.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function checkProviderBriefing(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}

final class ProviderStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private Closure $query) {}
    public function execute(?array $params=null): bool { $this->rows = ($this->query)($params ?? []); return true; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT,
        int $cursorOffset=0): mixed { return array_shift($this->rows) ?? false; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $mode === PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
    public function fetchColumn(int $column=0): mixed { return $this->rows[0][$column] ?? false; }
}

final class ProviderFixture extends PDO
{
    public array $grants = ['reports.view','expenses.manage'], $roots = [], $events = [], $followups = [];
    public bool $reading = true;
    public int $calls = 0;
    public function __construct() {}
    public function inTransaction(): bool { return $this->reading; }
    public function prepare(string $q, array $options=[]): PDOStatement|false
    {
        if (!$this->reading || !str_starts_with($q,'SELECT ') || str_contains($q,'FOR UPDATE')) {
            throw new LogicException('Expected a read-only snapshot.');
        }
        ++$this->calls;
        return new ProviderStatement(function (array $p) use ($q): array {
            if (str_contains($q,'FROM users u JOIN security_accounts')) {
                if (!$p) return [[17],[23]];
                return in_array($p[0],[17,23],true) ? [['active'=>$p[0] === 17]] : [];
            }
            if (str_starts_with($q,'SELECT DISTINCT p.code')) return array_map(static fn($v)=>[$v],$this->grants);
            if (str_contains($q,'FROM security_user_roles') || str_contains($q,'finance_schema')) return [[1]];
            if (str_contains($q,"table_name='hr_staff'")) return [];
            if (str_contains($q,"WHERE e.id=? AND e.kind='provider_requested'")) return [$this->roots[$p[0]]];
            if (str_contains($q,"WHERE e.target_type='purchase_source' AND e.target_id=?")) {
                return $this->followups[(int)substr($p[0],9)] ?? [];
            }
            if (str_starts_with($q,'SELECT * FROM finance_events')) {
                $kind = match (true) {
                    str_contains($q,"kind='request_approved'") => 'request_approved',
                    str_contains($q,"kind='cost_paid'") => 'cost_paid',
                    str_contains($q,"kind='pc_posted'") => 'pc_posted',
                };
                $id = (int)($kind === 'request_approved' ? $p[0] : $p[1]);
                return array_values(array_filter($this->events[$id],static fn($e)=>$e['kind'] === $kind));
            }
            if (str_starts_with($q,'SELECT p.id provider_id')) {
                $rows = [];
                foreach ($this->roots as $id=>$root) {
                    if (str_contains($q,"a.kind='request_approved'")) {
                        foreach ($this->events[$id] as $entry) {
                            if ($entry['kind'] === 'request_approved') {
                                $rows[] = ['provider_id'=>$id,'payload'=>$root['payload'],'amount_minor'=>$entry['amount_minor']];
                            }
                        }
                    } elseif (str_contains($q,"e.kind='pc_posted'")) {
                        foreach ($this->events[$id] as $entry) {
                            if ($entry['kind'] !== 'request_approved') $rows[] = ['provider_id'=>$id] + $entry;
                        }
                    } elseif (str_contains($q,"'pc_followup'")) {
                        foreach ($this->followups[$id] ?? [] as $note) $rows[] = ['provider_id'=>$id] + $note;
                    } else {
                        throw new LogicException('Unexpected provider batch.');
                    }
                }
                return $rows;
            }
            throw new LogicException('Unexpected query.');
        });
    }
}

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$db = new ProviderFixture();
$service = new PurchaseCorrectionService(new AccessService(new AccessRepository($db),'synthetic','cli','synthetic'),
    '2028-04-04 10:00:00');
$payment = ['actual_payer_id'=>23,'actual_paid_at'=>'2028-04-02 12:00:00','method'=>'momo','evidence'=>'PRIVATE'];
$adjustment = ['source_type'=>'provider','source_id'=>1,'cost_delta'=>-500,'paid_delta'=>125,
    'payment_id'=>12,'received_delta'=>0,'return_qty'=>0];
foreach ([1,2] as $id) {
    $db->roots[$id] = ['id'=>$id,'actor_id'=>23,'amount_minor'=>10000,'effective_date'=>'2028-04-02',
        'payload'=>'{"payee":"PRIVATE","payable":10000}'];
    $db->events[$id] = [
        ['id'=>$id*10+1,'kind'=>'request_approved','amount_minor'=>10000,'payload'=>'{}'],
        ['id'=>$id*10+2,'kind'=>'cost_paid','amount_minor'=>10000,
            'payload'=>json_encode($id === 1 ? $payment : ['method'=>'cash'],JSON_THROW_ON_ERROR)],
    ];
}
$db->events[1][] = ['id'=>13,'kind'=>'pc_posted','amount_minor'=>-500,'payload'=>json_encode($adjustment,JSON_THROW_ON_ERROR)];
$db->followups[1][] = ['id'=>14,'payload'=>'{"note":"PRIVATE"}'];
$first = $service->source(17,'provider',1);
$second = $service->source(17,'provider',2);
// Characterized before extracting payment evidence checks. Preserve field, error and row ordering.
checkProviderBriefing($first['token'] === 'ab3f80473567546b0a373747c321607b57537dd7606c4d4887d38b048eef38ea'
    && $second['token'] === 'cdb1d8c46a8ce371137cf4c3a5337b3bb1b15616d14eb67d14e68d58ca58e4a0',
    'existing source tokens unchanged for full and incomplete evidence');
$db->calls = 0;
$positions = $service->briefingProviders(17);
$baseline = $db->calls;
checkProviderBriefing($positions[1] === ['cost'=>9500,'paid'=>10125,'money_blockers'=>false,'followups'=>[]]
    && $positions[1]['cost'] === $first['cost'] && $positions[1]['paid'] === $first['paid']
    && !$first['money_blockers'] && count($first['followups']) === 1,
    'corrected cost and paid amount match the full source, including historical inactive payer');
checkProviderBriefing($positions[2]['money_blockers'] && count($second['money_blockers']) === 2
    && !str_contains(json_encode($positions,JSON_THROW_ON_ERROR),'PRIVATE'),
    'separate funding and original evidence enforced without exposing details');
foreach (range(3,10) as $id) {
    $db->roots[$id] = ['id'=>$id] + $db->roots[1];
    $db->events[$id] = [['id'=>$id*10+1] + $db->events[1][0]];
}
$db->events[3][] = ['id'=>32] + $db->events[3][0]; // Duplicate approval.
$db->events[4][] = ['id'=>42,'kind'=>'pc_posted','amount_minor'=>0,
    'payload'=>json_encode(['source_id'=>4] + $adjustment,JSON_THROW_ON_ERROR)]; // Missing payment.
$db->followups[5][] = ['payload'=>'malformed'];
$db->roots[6]['payload'] = 'malformed';
foreach ([7=>['paid_by'=>99],8=>['method'=>'card'],9=>['method'=>'cash','cash_funding'=>'separate_from_full_sales_deposit']] as $id=>$changes) {
    $db->events[$id][] = ['id'=>$id*10+2,'kind'=>'cost_paid','amount_minor'=>10000,
        'payload'=>json_encode($changes + $payment,JSON_THROW_ON_ERROR)];
}
$db->calls = 0;
$more = $service->briefingProviders(17);
checkProviderBriefing($db->calls === $baseline && $db->reading, 'fixed query count and caller retains snapshot');
checkProviderBriefing(array_keys($more) === [1,2,7,8,9,10], 'ambiguous approvals, broken corrections and malformed evidence isolated');
checkProviderBriefing($more[7]['money_blockers'] && $more[8]['money_blockers'] && !$more[9]['money_blockers']
    && $more[10]['paid'] === 0 && $more[10]['cost'] === 10000, 'payer, payment method, separate cash funding and genuine zero');
foreach ([[18,['reports.view','expenses.manage']], [17,['reports.view']], [17,['expenses.manage']]] as [$actor,$grants]) {
    $db->grants = $grants;
    try {
        $service->briefingProviders($actor);
        throw new LogicException('Unexpected provider access.');
    } catch (PermissionDenied) {}
}
checkProviderBriefing($db->reading, 'requires designated owner with purchasing and report access');
$db->reading = false;
try {
    $service->briefingProviders(17);
    throw new LogicException('Missing snapshot accepted.');
} catch (RuntimeException) {
    checkProviderBriefing(!$db->reading, 'existing snapshot required');
}
