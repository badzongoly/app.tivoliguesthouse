<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use RuntimeException;
use Tivoli\Service\AccessService;

/** Separate from property reminders. No clock tick can close a financial period. */
final class ScheduleService
{
    private readonly Journal $journal;
    private readonly ReportService $reports;

    public function __construct(private readonly AccessService $access)
    {
        $this->journal = new Journal($access);
        $this->reports = new ReportService($access);
    }

    public function tick(int $actor, DateTimeImmutable $now, string $first, string $time, ?NoticeService $notices = null): array
    {
        $this->reports->permit($actor);
        $key = hash('sha256', 'assurance:schedule:'.$actor);
        $last = $this->journal->latest('schedule', $key)['data'] ?? null;
        if ($last && $first !== $last['first']) {
            throw new RuntimeException('Keep the original activation date to preserve the catch-up history.');
        }
        $plan = Schedule::due($now, $first, $time, $last['slot'] ?? null);
        $saved = 0;
        foreach ($plan['days'] as $slot => $jobs) {
            $runs = [];
            foreach ($jobs as $kind => $job) {
                // Generation owns its snapshot. Retrying a crash before the checkpoint reuses the same run.
                $report = $this->reports->generate($actor, $kind, $job['end'], $job['key'], true);
                if ($report['kind'] !== $kind || $report['end'] !== $job['end'] || !$report['run_id']) {
                    throw new RuntimeException('Scheduled run does not match the requested period.');
                }
                $runs[$kind] = ['id'=>$report['run_id'], 'end'=>$job['end'], 'complete'=>$report['complete']];
            }
            $saved += $this->access->transaction(function () use ($actor, $slot, $key, $runs, $first, $time, $now, $notices) {
                $this->reports->permit($actor);
                $prior = $this->journal->latest('schedule', $key)['data'] ?? null;
                if ($prior && $prior['first'] !== $first) throw new RuntimeException('Schedule configuration changed.');
                if ($prior && $prior['slot'] >= $slot) return 0;
                $current = $slot === Schedule::today($now);
                $notice = 'disabled';
                if (!$current) {
                    $notice = 'backfill';
                } elseif ($notices !== null) {
                    $notice = $notices->queue($actor, $now, $runs);
                }
                $this->journal->append($actor, 'schedule', $key, compact('first','time','slot','runs','notice'));
                return count($runs);
            });
        }
        // Dispatch must run even when a restart finds no outstanding report slot.
        return ['generated'=>$saved, 'more'=>$plan['more'], 'delivery'=>$notices?->dispatch($actor, $now) ?? 'disabled'];
    }
}
