<?php
declare(strict_types=1);

// Offline contract test. No bootstrap, connection, sessions, provider, or application configuration.
if (PHP_SAPI !== 'cli') exit(1);

use Tivoli\Assurance\Journal;
use Tivoli\Assurance\ReportService;
use Tivoli\Assurance\ReportSnapshot;
use Tivoli\Repository\AccessRepository;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;

spl_autoload_register(static function (string $class): void {
    // The full exception register can construct PayrollService, which includes the HR bootstrap.
    if ($class === 'Tivoli\\Service\\OwnerExceptionService' || $class === 'Tivoli\\Service\\PayrollService') {
        throw new RuntimeException('Synthetic register unavailable.');
    }
    if (str_starts_with($class, 'Tivoli\\')) {
        require dirname(__DIR__,2).'/src/'.str_replace('\\','/',substr($class,7)).'.php';
    }
});
putenv('TIVOLI_TEST_MODE=0');
putenv('TIVOLI_FINANCE_OWNER_USER_ID=12');
function access_config(): array
{
    return ['audit_key'=>str_repeat('f',64), 'assurance_model'=>['mode'=>'off']];
}

final class StorageStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private Closure $query) {}
    public function execute(?array $params=null): bool
    {
        $this->rows = ($this->query)($params ?? []);
        return true;
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $mode === PDO::FETCH_COLUMN ? array_column($this->rows,0) : $this->rows;
    }
    public function fetchColumn(int $column=0): mixed
    {
        return $this->rows ? array_values(array_shift($this->rows))[$column] : false;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT,
        int $cursorOffset=0): mixed
    {
        return array_shift($this->rows) ?? false;
    }
}

/** Only emulate authorisation, locking and audit storage. Every operational feed is down. */
final class StorageFixture extends PDO
{
    public array $audit = [];
    public bool $admin = true, $salary = true, $suspended = false, $revokeOnLock = false;
    public string $fail = '';
    public int $snapshots = 0, $unexpectedWrites = 0, $feedFailures = 0;
    private ?array $before = null;
    private int $sequence = 0;
    private bool $readOnly = false, $locked = false;

    public function __construct() {}
    public function beginTransaction(): bool
    {
        if ($this->inTransaction()) throw new LogicException('Nested transaction.');
        $this->before = $this->audit;
        return true;
    }
    public function exec(string $statement): int|false
    {
        if ($statement === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') return 0;
        if ($statement !== 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') {
            throw new LogicException('Unexpected transaction statement.');
        }
        $this->beginTransaction();
        $this->readOnly = true;
        ++$this->snapshots;
        return 0;
    }
    public function inTransaction(): bool { return $this->before !== null; }
    public function commit(): bool
    {
        if (!$this->locked || $this->readOnly) throw new LogicException('Unexpected commit.');
        $this->before = null;
        $this->locked = false;
        return true;
    }
    public function rollBack(): bool
    {
        $this->audit = $this->before;
        $this->before = null;
        $this->locked = $this->readOnly = false;
        return true;
    }
    public function lastInsertId(?string $name=null): string|false { return (string)$this->sequence; }
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        $q = preg_replace('/\s+/', ' ', trim($query));
        return new StorageStatement(function(array $p) use ($q): array {
            if (str_contains($q,'FROM users u JOIN security_accounts')) {
                return [['id'=>$p[0], 'active'=>1, 'must_change_password'=>0]];
            }
            if (str_starts_with($q,'SELECT DISTINCT p.code')) {
                $rows = [['reports.view'],['payments.view'],['bookings.manage'],['rooms.manage'],
                    ['sales.view'],['stock.manage'],['expenses.manage'],['expenses.approve']];
                if ($this->salary) $rows[] = ['hr.salary'];
                return $rows;
            }
            if (str_starts_with($q,'SELECT r.name FROM security_roles')) return $this->admin ? [['admin']] : [];
            if (str_contains($q,'FROM security_user_roles ur JOIN security_roles')) return $this->admin ? [[1]] : [];
            if (str_contains($q,'FROM information_schema.tables')) {
                return str_contains($q,"table_name='finance_schema'") || str_contains($q,"table_name='hr_staff'") ? [[1]] : [];
            }
            if (str_starts_with($q,'SELECT id FROM hr_staff WHERE user_id=')) return $this->suspended ? [[1]] : [];
            if ($q === 'SELECT id FROM finance_schema WHERE id=1') return [[1]];
            if ($q === 'SELECT id FROM security_state WHERE id=1 FOR UPDATE') {
                if ($this->readOnly || !$this->inTransaction()) throw new LogicException('Unexpected write lock.');
                $this->locked = true;
                if ($this->revokeOnLock) $this->salary = false;
                return [[1]];
            }
            if (str_starts_with($q,'INSERT INTO security_audit(') && !$this->readOnly
                && $p[2] === 'assurance' && ($this->locked || $p[4] === 'denied')) {
                if ($p[1] === $this->fail) throw new RuntimeException('Injected audit fault.');
                $id = ++$this->sequence;
                $this->audit[$id] = compact('id') + ['actor_id'=>$p[0], 'action'=>$p[1], 'target_id'=>$p[3],
                    'outcome'=>$p[4], 'occurred_at'=>'2026-01-02 12:34:56', 'details'=>$p[7]];
                return [];
            }
            if (str_contains($q, "FROM security_audit WHERE target_type='assurance'")
                && str_contains($q, "outcome='recorded'")) {
                $rows = [];
                foreach ($this->audit as $event) {
                    if ($event['outcome'] !== 'recorded') continue;
                    if (str_contains($q,'AS key_tag')) {
                        return [['key_tag'=>json_decode($event['details'],true,512,JSON_THROW_ON_ERROR)['key_tag']]];
                    }
                    if ($event['action'] !== $p[0] || (isset($p[1]) && $p[1] !== $event['target_id'])) continue;
                    $rows[] = $event;
                }
                return str_ends_with($q,'ORDER BY id DESC LIMIT 1') ? array_slice($rows,-1) : $rows;
            }
            if (!str_starts_with($q,'SELECT ')) ++$this->unexpectedWrites;
            if (!$this->readOnly) throw new LogicException('Unexpected fixture query: '.substr($q,0,95));
            ++$this->feedFailures;
            throw new RuntimeException('Synthetic feed unavailable.');
        });
    }
}

$count = 0;
function storageCheck(bool $ok, string $test): void
{
    global $count;
    if (!$ok) throw new LogicException($test);
    ++$count;
    echo 'PASS '.$test.PHP_EOL;
}
function storageReject(callable $attempt, string $type, string $test, string $message=''): void
{
    try {
        $attempt();
    } catch (Throwable $e) {
        if ($e::class !== $type || ($message !== '' && !str_contains($e->getMessage(), $message))) throw $e;
        storageCheck(true, $test);
        return;
    }
    throw new LogicException('Expected rejection for '.$test);
}

$db = new StorageFixture();
$access = new AccessService(new AccessRepository($db),'synthetic','in-memory','fixture');
$service = new ReportService($access);
$journal = new Journal($access);
$day = '2025-12-28';
$key = str_repeat('a',32);
$generate = fn() => $service->generate(12,'daily',$day,$key);
storageReject(fn() => $journal->append(12,'claim','key',[]),RuntimeException::class,'Append requires a transaction');
storageReject(fn() => $access->transaction(fn() => $journal->append(0,'claim','key',[])),
    RuntimeException::class,'Anonymous journal append rolls back');
storageReject(fn() => $service->view(13,'daily',$day),PermissionDenied::class,'An administrator outside the owner role cannot preview');
storageCheck(!$db->snapshots && count($db->audit)===1 && $db->audit[1]['action']==='assurance.denied',
    'Denied preview audits without opening a report snapshot');

$preview = $service->view(12,'daily',$day);
$partial = $preview['report'];
storageCheck(!$preview['archived'] && !$preview['history'] && !$journal->events('report')
    && count($journal->events('view'))===1, 'Preview records the view only');
storageCheck(!$partial['complete'] && $partial['coverage']['finance']==='unavailable'
    && $partial['coverage']['cash']==='unavailable' && $partial['coverage']['investigations']==='unavailable'
    && $partial['summary']===null && $partial['metrics']===null && $partial['findings']===null,
    'Lost feeds leave an incomplete report with unknown figures and findings');
storageCheck($partial['merchant']['status']==='unavailable' && $partial['merchant']['totals']===null
    && $partial['merchant']['days_covered']===0, 'No approved merchant source gives no independent totals');
storageCheck($partial['explanation']['status']==='disabled' && $partial['explanation']['meta']['attempts']===0,
    'No model call on preview');
storageReject(fn() => $service->acknowledge(12,'daily',$day,$partial['run_id']),RuntimeException::class,
    'Preview cannot be acknowledged as a saved report','unavailable');

$saved = $generate();
$run = $saved['run_id'];
$read = fn() => $service->view(12,'daily',$day,$run);
$ack = fn() => $service->acknowledge(12,'daily',$day,$run);
storageCheck(!$saved['complete'] && $saved['explanation']['status']==='incomplete'
    && $saved['explanation']['meta']['attempts']===0 && !$journal->events('model_start'),
    'Missing source coverage blocks explanations on saved runs');
storageCheck($saved['digest']===ReportSnapshot::digest($saved) && $saved['digest']===$partial['digest']
    && $saved['run_id']!==$partial['run_id'], 'Identical evidence keeps its digest across distinct run IDs');
storageCheck($service->latest(12,'daily',$day)===$saved && $service->latest(12,'weekly',$day)===null,
    'Report index is period specific');
$raw = json_encode($db->audit,JSON_THROW_ON_ERROR);
storageCheck(!str_contains($raw,$run) && !str_contains($raw,$day) && !str_contains($raw,$key)
    && !str_contains($raw,$saved['digest']), 'No plaintext period, run, key or digest in stored metadata');
$priorSnapshots = $db->snapshots;
storageCheck($generate()===$saved && $db->snapshots===$priorSnapshots && count($journal->events('claim'))===1
    && count($journal->events('report'))===1 && count($journal->events('report_index'))===1
    && count($journal->events('retry'))===1, 'Duplicate generation returns the original run without a second source read');
storageReject(fn() => $service->generate(12,'weekly',$day,$key),InvalidArgumentException::class,
    'A key cannot be reused for a different period');
storageReject(fn() => $service->view(12,'weekly',$day,$run),RuntimeException::class,
    'A daily run cannot be opened through a weekly link','unavailable');
$history = $read();
storageCheck($history['archived'] && !$history['superseded'] && $history['seen']===null
    && $history['report']===$saved && $history['history'][0]['run_id']===$run && $db->snapshots===$priorSnapshots,
    'History opens the exact saved report without recalculation');

$before = $db->audit;
$db->fail = 'assurance.view';
storageReject($read,RuntimeException::class,'Read fails when its audit cannot persist','Injected audit fault');
$db->fail = 'assurance.seen';
storageReject($ack,RuntimeException::class,'Failed acknowledgement cannot mark the report seen','Injected audit fault');
storageCheck($db->audit===$before && !$journal->events('seen') && !$db->inTransaction(),
    'Read and acknowledgement faults leave no partial audit');
$db->fail = '';
$ack();
$ack();
storageCheck(count($journal->events('seen'))===1 && $read()['seen']==='2026-01-02 12:34:56',
    'Acknowledgement is durable and idempotent');

$second = fn() => $service->generate(12,'daily',$day,str_repeat('b',32));
$db->fail = 'assurance.report_index';
storageReject($second,RuntimeException::class,'Injected failure after report append','Injected audit fault');
$claims = $journal->events('claim');
storageCheck(count($claims)===2 && count($journal->events('report'))===1
    && $service->latest(12,'daily',$day)===$saved && !$db->inTransaction(),
    'Failed index append rolls back its report, preserving the earlier index and new claim');
$db->fail = '';
$recovered = $second();
storageCheck($recovered['run_id']===$claims[1]['data']['run_id'] && $recovered['explanation']['status']==='retry'
    && $recovered['explanation']['meta']['attempts']===0 && count($journal->events('report'))===2
    && count($journal->events('report_index'))===2 && count($journal->events('claim'))===2,
    'Retry finishes the retained claim without another provider attempt');
$old = $read();
storageCheck($old['superseded'] && $old['report']===$saved && count($old['history'])===2
    && $old['history'][0]['run_id']===$recovered['run_id']
    && $service->view(12,'daily',$day,$recovered['run_id'])['seen']===null,
    'Superseded history retains the original report and acknowledgement on its own run');

$delayed = array_replace($saved, ['run_id'=>str_repeat('d',32),'as_of'=>'2025-12-29 10:00:00']);
$access->transaction(function () use ($journal,$delayed,$day) {
    $journal->append(12,'report',$delayed['run_id'],$delayed);
    $journal->append(12,'report_index','12:daily:'.$day,
        array_intersect_key($delayed,array_flip(['run_id','as_of','generated_at','complete','scheduled','digest'])));
});
storageCheck($service->latest(12,'daily',$day)===$recovered
    && $service->view(12,'daily',$day,$delayed['run_id'])['superseded']
    && !$service->view(12,'daily',$day,$recovered['run_id'])['superseded'],
    'Late worker cannot supersede a newer cutoff');

storageReject(fn() => new Journal($access,str_repeat('g',64)),RuntimeException::class,
    'A changed key cannot hide old claims','key changed');
$reportId = $journal->latest('report',$run)['id'];
$original = $db->audit[$reportId];
$db->audit[$reportId]['actor_id'] = 13;
storageReject($read,RuntimeException::class,'Authenticated evidence rejects changed actors','inconsistent');
$db->audit[$reportId] = $original;
$envelope = json_decode($original['details'],true,512,JSON_THROW_ON_ERROR);
$envelope['sealed'][3] = $envelope['sealed'][3]==='A' ? 'B' : 'A';
$db->audit[$reportId]['details'] = json_encode($envelope,JSON_THROW_ON_ERROR);
storageReject($read,RuntimeException::class,'Altered encrypted evidence cannot be read','authentication failed');
$db->audit[$reportId] = $original;

$db->admin = false;
storageReject($read,PermissionDenied::class,'Revoked administrator cannot reopen a stored run');
$db->admin = true;
$db->suspended = true;
storageReject($generate,PermissionDenied::class,'Suspended staff cannot obtain a retry result');
$db->suspended = false;
$db->revokeOnLock = true;
$before = $db->audit;
storageReject($read,PermissionDenied::class,'Recheck inside the write lock blocks a withdrawn source grant');
storageCheck($db->audit===$before && !$db->inTransaction(), 'Authorisation loss under lock releases the transaction');
$db->revokeOnLock = false;
storageReject($ack,PermissionDenied::class,'Missing payroll permission blocks acknowledgement');
$db->salary = true;
putenv('TIVOLI_FINANCE_OWNER_USER_ID=13');
storageReject($read,PermissionDenied::class,'Former owner loses history immediately');
storageReject(fn() => $service->view(13,'daily',$day,$run),RuntimeException::class,
    'A new owner cannot access an earlier owner’s report by run ID','unavailable');
storageCheck($db->feedFailures > 0 && !$db->unexpectedWrites && !$db->inTransaction(),
    'Feed failures occurred inside read-only snapshots, with no business writes');
storageCheck(!array_filter(get_included_files(), static fn(string $file): bool =>
    str_contains(str_replace('\\','/',$file),'/bootstrap/')), 'No application bootstrap was loaded');
echo "TOTAL $count offline report storage assertions. No SQL or HTTP executed.".PHP_EOL;
