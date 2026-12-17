<?php
declare(strict_types=1);

use Tivoli\Infrastructure\HrVault;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\PayrollService;

// Synthetic encrypted evidence only. No HR bootstrap, configuration files or database connection.
if (PHP_SAPI !== 'cli') exit(1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class,'Tivoli\\')) require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
});
function checkPayrollBriefing(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException("FAIL $test");
    echo "PASS $test\n";
}

final class PayrollBriefingStatement extends PDOStatement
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

final class PayrollBriefingDb extends PDO
{
    public bool $reading = false, $claim = true, $lost = false;
    public int $batches = 0, $grantChecks = 0, $unexpected = 0;
    public int $hrColumns = 2, $schemaChecks = 0, $draftTables = 2;
    public array $events = [], $grants = ['reports.view','hr.salary'];
    public function __construct() {}
    public function inTransaction(): bool { return $this->reading; }
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        if (!$this->reading || !str_starts_with($query,'SELECT ') || str_contains($query,'FOR UPDATE')) {
            ++$this->unexpected;
            throw new LogicException('Expected a read-only snapshot.');
        }
        return new PayrollBriefingStatement(function (array $params) use ($query): array {
            if (str_contains($query,'FROM users u JOIN security_accounts')) return [['active'=>1]];
            if (str_starts_with($query,'SELECT DISTINCT p.code')) {
                ++$this->grantChecks;
                return array_map(static fn($code)=>[$code],$this->grants);
            }
            if (str_contains($query,'FROM security_user_roles') || str_contains($query,'finance_schema')) return [[1]];
            if (str_contains($query,'FROM finance_events e JOIN users u') && str_contains($query,'ORDER BY e.id') && !$params) {
                ++$this->batches;
                return $this->events;
            }
            if (str_contains($query, 'FROM information_schema.columns') && str_contains($query, "table_name='hr_staff'")
                && str_contains($query, "column_name IN ('id','user_id')")) {
                ++$this->schemaChecks;
                return [[$this->hrColumns]];
            }
            if (str_contains($query, "table_name IN ('hr_salary_versions','hr_catalogue')")) return [[$this->draftTables]];
            if (str_contains($query,"AND kind='payroll_requested'")) {
                if ($this->lost) {
                    $this->reading = false;
                    throw new PDOException('Snapshot lost.');
                }
                return $params === [111] ? [['target_type'=>'staff','target_id'=>'3','amount_minor'=>10000,
                    'payload'=>'{"period":"2028-01","staff_id":3,"payroll_id":20}']] : [];
            }
            if (str_contains($query,"WHERE target_type='request'")) {
                return $params === ['111'] ? [
                    ['id'=>112,'kind'=>'request_approved','amount_minor'=>10000,
                        'payload'=>'{"request_kind":"payroll_requested","payroll_id":20}'],
                    ['id'=>113,'kind'=>'cost_paid','actor_id'=>17,'amount_minor'=>10000,
                        'payload'=>'{"method":"momo","payroll_id":20}'],
                    ['id'=>114,'kind'=>'payroll_adjustment','actor_id'=>17,'amount_minor'=>0,
                        'payload'=>'{"type":"payment","cost_delta":0,"paid_delta":125,"payroll_id":20}'],
                ] : [];
            }
            if (str_contains($query,'FROM finance_claims')) {
                return $this->claim && $params === [hash('sha256','synthetic')] ? [[113]] : [];
            }
            ++$this->unexpected;
            throw new LogicException('Unexpected enrichment or source lookup.');
        });
    }
}

putenv('TIVOLI_FINANCE_OWNER_USER_ID=17');
$db = new PayrollBriefingDb();
$access = new AccessService(new AccessRepository($db),'synthetic','cli','synthetic');
$vault = new HrVault(bin2hex(random_bytes(32)));
// Skip the constructor's site bootstrap and inject only an ephemeral test vault.
$type = new ReflectionClass(PayrollService::class);
$service = $type->newInstanceWithoutConstructor();
foreach (['access'=>$access,'vault'=>$vault,'clock'=>'2028-02-01 09:00:00'] as $name=>$value) {
    $type->getProperty($name)->setValue($service,$value);
}
$event = static function (int $id, string $kind, int $target=0, array $extra=[]) use ($db,$vault): void {
    $key = bin2hex(random_bytes(16));
    $safe = ['staff_id'=>3,'period'=>'2028-01','key'=>$key];
    $data = $extra + ['_target'=>$target,'staff_id'=>3,'period'=>'2028-01','note'=>'PRIVATE'];
    $safe['sealed'] = $vault->seal(json_encode($data,JSON_THROW_ON_ERROR),'payroll:'.$kind.':'.$key);
    $db->events[] = ['id'=>$id,'kind'=>$kind,'target_id'=>(string)$target,'actor_id'=>17,
        'created_at'=>'2028-01-31 13:00:00','payload'=>json_encode($safe,JSON_THROW_ON_ERROR)];
};
$event(10,'payroll_draft');
try {
    $service->briefingPositions(17);
    throw new LogicException('Missing snapshot accepted.');
} catch (RuntimeException) {
    checkPayrollBriefing(!$db->batches && !$db->unexpected, 'snapshot required before any lookup');
}
$db->reading = true;
foreach ([[18,['hr.salary','reports.view']], [17,['hr.salary']], [17,['reports.view']]] as [$actor,$grants]) {
    $db->grants = $grants;
    try {
        $service->briefingPositions($actor);
        throw new LogicException('Unauthorized payroll access.');
    } catch (PermissionDenied) {}
}
checkPayrollBriefing($db->batches === 0, 'designated owner, report access and salary authority required');
$db->grants = ['reports.view','hr.salary'];
$db->grantChecks = 0;
$single = $service->briefingPositions(17);
$baseline = $db->grantChecks;
checkPayrollBriefing($single[10]['status'] === 'draft' && $single[10]['due'] === null, 'draft has no invented liability');

$event(11,'payroll_prepared',10,['snapshot'=>[]]);
$event(12,'payroll_returned',10);
$event(20,'payroll_draft');
$approved = ['staff_id'=>3,'period'=>'2028-01','wallet'=>'PRIVATE','cost'=>10000,'net'=>10000,
    'approval_event_id'=>112,'approved_at'=>'2028-01-31 11:00:00'];
$event(21,'payroll_approved',20,['snapshot'=>$approved,'request_id'=>111]);
$event(22,'payroll_paid',20,['amount'=>10000,'canonical_id'=>113,'reference'=>'Synthetic',
    'wallet'=>'PRIVATE','paid_at'=>'2028-01-31 12:00:00']);
$event(23,'payroll_published',20);
$event(24,'payroll_corrected',20,['type'=>'payment','payment_id'=>22,'before_amount'=>10000,
    'after_amount'=>10125,'paid_delta'=>125,'cost_delta'=>0,'canonical_id'=>114]);
$event(30,'payroll_draft');
$event(31,'payroll_approved',30,['snapshot'=>$approved,'request_id'=>404]);
$event(32,'payroll_published',30);
$event(40,'payroll_draft');
$event(41,'payroll_prepared',40,['_target'=>10,'snapshot'=>[]]);
$event(50,'payroll_draft');
$event(51,'payroll_prepared',50,['snapshot'=>[]]);
$db->grantChecks = 0;
$rows = $service->briefingPositions(17);
checkPayrollBriefing($db->batches === 2 && $db->grantChecks === $baseline && !$db->unexpected && $db->reading,
    'one event batch per call, fixed grant checks and no HR enrichment');
checkPayrollBriefing($rows[20] === ['period'=>'2028-01','status'=>'approved','recovery_due'=>125,'due'=>0,
    'published_current'=>false,'source_errors'=>false], 'corrected transfer reopens statement with exact recovery');
checkPayrollBriefing($rows[30]['source_errors'] && $rows[30]['published_current'] && $rows[30]['due'] === 10000,
    'missing canonical approval remains visible even after publication');
checkPayrollBriefing(!isset($rows[40]) && $rows[10]['status'] === 'revision' && $rows[50]['status'] === 'review'
    && !str_contains(json_encode($rows,JSON_THROW_ON_ERROR),'PRIVATE'), 'bad sealed link isolated and private terms omitted');
$db->hrColumns = 0;
checkPayrollBriefing($service->briefingPositions(17) === [] && $db->reading && !$db->unexpected,
    'missing HR table leaves every original draft unavailable for the register');
$db->hrColumns = 1;
checkPayrollBriefing($service->briefingPositions(17) === [] && $db->schemaChecks === 4 && !$db->unexpected,
    'partial HR schema cannot mark a payroll settled and the check reads metadata only');
$db->hrColumns = 2;
$db->draftTables = 1;
$partial = $service->briefingPositions(17);
checkPayrollBriefing(!isset($partial[10]) && !isset($partial[50]) && $partial[20] === $rows[20] && !$db->unexpected,
    'missing salary sources affect pending drafts without hiding approved recoveries');
$db->draftTables = 2;
$db->claim = false;
checkPayrollBriefing($service->briefingPositions(17)[20]['source_errors'], 'missing MoMo claim remains a source error');
$db->lost = true;
try {
    $service->briefingPositions(17);
    throw new LogicException('Incomplete snapshot released.');
} catch (PDOException) {
    checkPayrollBriefing(!$db->reading, 'lost snapshot rejects the batch');
}
