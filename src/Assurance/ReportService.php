<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Tivoli\Security\PermissionDenied;
use Tivoli\Service\AccessService;
use Tivoli\Service\FinanceService;
use Tivoli\Service\ReminderSources;

/** All entry points re-evaluate the finance owner and the union of source permissions. */
final class ReportService
{
    private const GRANTS = [
        'reports.view','payments.view','bookings.manage','rooms.manage','sales.view',
        'stock.manage','expenses.manage','expenses.approve','hr.salary',
    ];

    public function __construct(private readonly AccessService $access) {}

    public function allowed(int $actor): bool
    {
        return $actor > 0 && (new FinanceService($this->access))->canPostLate($actor)
            && (new ReminderSources($this->access,gmdate('Y-m-d H:i:s'),[]))->active($actor)
            && !array_diff(self::GRANTS, $this->access->repo->privileges($actor));
    }

    public function permit(int $actor): void
    {
        if (!$this->allowed($actor)) {
            if (!$this->access->repo->db->inTransaction()) {
                $this->access->audit($actor, 'assurance.denied', 'assurance', null, 'denied');
            }
            throw new PermissionDenied('Revenue assurance requires the designated owner and all source permissions.');
        }
    }

    public static function period(string $kind, string $end = '', ?DateTimeImmutable $clock = null): array
    {
        $zone = new DateTimeZone('Africa/Accra');
        $today = ($clock ?? new DateTimeImmutable())->setTimezone($zone)->setTime(0,0);
        $week = $kind === 'weekly';
        if ($end === '') $end = ($week ? $today->modify('monday this week') : $today)->modify('-1 day')->format('Y-m-d');
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $zone);
        if (!in_array($kind, ['daily','weekly'], true) || !$day || $end !== $day->format('Y-m-d')
            || $day >= $today || $end < ($week ? '2000-01-09' : '2000-01-01') || ($week && $day->format('N') !== '7')) {
            throw new InvalidArgumentException('Choose a completed Ghana day or a Sunday ending a completed week.');
        }
        $start = $week ? $day->modify('-6 days')->format('Y-m-d') : $end;
        return compact('kind','start','end');
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new InvalidArgumentException('Invalid report identifier.');
        return $id;
    }

    private function stored(Journal $journal, int $actor, array $window, string $run): array
    {
        $row = $journal->latest('report', self::id($run));
        $report = $row['data'] ?? [];
        if (($row['actor_id'] ?? null) !== $actor || ($report['run_id'] ?? null) !== $run
            || array_intersect_key($report, $window) != $window
            || !hash_equals($report['digest'] ?? '', ReportSnapshot::digest($report))) {
            throw new RuntimeException('This run is unavailable.');
        }
        return $report;
    }

    private function history(Journal $journal, int $actor, array $window): array
    {
        $rows = $journal->events('report_index', $actor.':'.$window['kind'].':'.$window['end']);
        // A slow provider must not replace newer evidence by finishing later.
        usort($rows, static fn($a,$b)=>strcmp($b['data']['as_of'],$a['data']['as_of']) ?: $b['id'] <=> $a['id']);
        return array_column($rows, 'data');
    }

    /** Internal notice check. Caller may already own the operational transaction. */
    public function latest(int $actor, string $kind, string $end): ?array
    {
        $this->permit($actor);
        $window = self::period($kind, $end);
        $journal = new Journal($this->access);
        $index = $this->history($journal, $actor, $window);
        return $index ? $this->stored($journal, $actor, $window, $index[0]['run_id']) : null;
    }

    /** A preview never calls the model. History, print and preview all require a durable read audit. */
    public function view(int $actor, string $kind, string $end = '', string $run = ''): array
    {
        $this->permit($actor);
        $window = self::period($kind, $end);
        $journal = new Journal($this->access);
        $report = $run === '' ? (new ReportSnapshot($this->access))->read($actor, $window)
            : $this->stored($journal, $actor, $window, $run);
        $history = $this->history($journal, $actor, $window);
        return $this->access->transaction(function () use ($journal, $actor, $history, $report, $run) {
            $this->permit($actor);
            $ack = $run === '' ? null : $journal->latest('seen', $actor.':'.$run);
            $journal->append($actor, 'view', $report['run_id'], [
                'digest'=>$report['digest'],'saved'=>$run !== '', 'coverage'=>$report['coverage'],
            ]);
            return compact('report','history') + ['archived'=>$run !== '',
                'superseded'=>$run !== '' && ($history[0]['run_id'] ?? null) !== $run,
                'seen'=>$ack['created_at'] ?? null];
        });
    }

    public function acknowledge(int $actor, string $kind, string $end, string $run): void
    {
        $this->permit($actor);
        $window = self::period($kind, $end);
        $this->access->transaction(function () use ($actor, $window, $run) {
            $this->permit($actor);
            $journal = new Journal($this->access);
            $report = $this->stored($journal, $actor, $window, $run);
            if (!$journal->latest('seen', $actor.':'.$run)) {
                $journal->append($actor, 'seen', $actor.':'.$run, ['digest'=>$report['digest']]);
            }
        });
    }

    public function generate(int $actor, string $kind, string $end, string $key, bool $scheduled = false): array
    {
        $this->permit($actor);
        $window = self::period($kind, $end);
        $op = $actor.':'.($scheduled ? 'schedule' : 'manual').':'.self::id($key);
        $journal = new Journal($this->access);
        $claim = $this->access->transaction(function () use ($actor, $journal, $window, $op) {
            $this->permit($actor);
            $prior = $journal->latest('claim', $op);
            if ($prior) {
                if ($prior['data']['period'] !== $window) throw new InvalidArgumentException('The request key was already used.');
                $run = $prior['data']['run_id'];
                if ($journal->latest('report', $run)) {
                    $saved = $this->stored($journal, $actor, $window, $run);
                    $journal->append($actor, 'retry', $run, ['digest'=>$saved['digest']]);
                    return ['saved'=>$saved];
                }
                // Crash recovery can finish deterministically, but never repeats an uncertain provider call.
                return ['run_id'=>$run,'first'=>false];
            }
            $run = bin2hex(random_bytes(16));
            $journal->append($actor, 'claim', $op, ['period'=>$window,'run_id'=>$run]);
            return ['run_id'=>$run,'first'=>true];
        });
        if (isset($claim['saved'])) return $claim['saved'];

        $report = (new ReportSnapshot($this->access))->read($actor, $window, $claim['run_id']);
        $report['scheduled'] = $scheduled;
        $run = $claim['run_id'];
        $this->permit($actor);
        $config = \access_config()['assurance_model'] ?? [];
        $adapter = new ExplanationService(is_array($config) ? $config : ['mode'=>'invalid']);
        $status = match (true) {
            !$claim['first'] => 'retry',
            !$report['complete'] => 'incomplete',
            time() - strtotime($report['as_of'].' UTC') >= 60 => 'stale',
            default => 'pending',
        };
        $report['explanation'] = $adapter->planned($status);
        if ($report['explanation']['status'] === 'pending') {
            if ($config['mode'] === 'synthetic') SyntheticGuard::verify($this->access);
            $existing = $this->access->transaction(function () use ($actor, $journal, $run, $report, $window) {
                $this->permit($actor);
                if ($journal->latest('report', $run)) {
                    $journal->append($actor, 'retry', $run, ['status'=>'already_saved']);
                    return $this->stored($journal, $actor, $window, $run);
                }
                $journal->append($actor, 'model_start', $run, [
                    'digest'=>$report['digest'], 'coverage'=>$report['coverage'],
                    'rule_version'=>$report['rule_version'], 'meta'=>$report['explanation']['meta'],
                ]);
                return null;
            });
            if ($existing) return $existing;
            $answer = time() - strtotime($report['as_of'].' UTC') >= 60
                ? $adapter->planned('stale') : $adapter->explain($report['findings']);
            $this->permit($actor);
            // Re-read outside the write lock. A changed source invalidates every proposed explanation.
            $current = (new ReportSnapshot($this->access))->read($actor, $window, $run);
            if ($current['digest'] !== $report['digest'] || time() - strtotime($report['as_of'].' UTC') >= 60) {
                $answer['items'] = [];
                $answer['status'] = 'stale';
                $report = $current;
                $report['scheduled'] = $scheduled;
            }
            $report['explanation'] = $answer;
        }
        $report['generated_at'] = gmdate('Y-m-d H:i:s');
        return $this->access->transaction(function () use ($actor, $window, $report, $journal, $run) {
            $this->permit($actor);
            if ($journal->latest('report', $run)) {
                $journal->append($actor, 'retry', $run, ['meta'=>$report['explanation']['meta']]);
                return $this->stored($journal, $actor, $window, $run);
            }
            $indexKey = $actor.':'.$window['kind'].':'.$window['end'];
            $journal->append($actor, 'report', $run, $report);
            $journal->append($actor, 'report_index', $indexKey, array_intersect_key($report,
                array_flip(['run_id','as_of','generated_at','complete','scheduled','digest'])));
            return $report;
        });
    }
}
