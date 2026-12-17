<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use Throwable;
use Tivoli\Service\AccessService;

/**
 * Synthetic transport only. No provider, contact, HTTP endpoint or staff recipient.
 * The transport receives only a random correlation token and fixed invitation.
 */
final class NoticeService
{
    private readonly Journal $journal;
    private readonly ReportService $reports;

    public function __construct(
        private readonly AccessService $access,
        private readonly Closure $fakeSend,
        private readonly Closure $consentBinding,
        private readonly string $fakeSigningKey
    ) {
        SyntheticGuard::verify($access);
        if (PHP_SAPI !== 'cli' || getenv('TIVOLI_TEST_MODE') !== '1' || strlen($fakeSigningKey) < 32) {
            throw new RuntimeException('Only a signed synthetic notice rehearsal is supported.');
        }
        $this->journal = new Journal($access);
        $this->reports = new ReportService($access);
    }

    private function key(int $actor, string $slot): string
    {
        return hash('sha256', 'assurance:invitation:'.$actor.':'.$slot);
    }

    private function eligible(int $actor, array $runs): ?string
    {
        $binding = ($this->consentBinding)($actor);
        if (!$runs || !is_string($binding) || !preg_match('/^[a-f0-9]{64}$/D', $binding)) return null;
        foreach ($runs as $kind => $run) {
            $latest = $this->reports->latest($actor, $kind, $run['end']);
            if (($latest['run_id'] ?? null) !== $run['id']) return null;
        }
        return $binding;
    }

    /** Called under the same lock as the checkpoint. One invitation covers both Monday reports. */
    public function queue(int $actor, DateTimeImmutable $now, array $runs): string
    {
        if (!$this->access->repo->db->inTransaction()) throw new RuntimeException('Schedule lock required.');
        $this->reports->permit($actor);
        $slot = Schedule::today($now);
        $key = $this->key($actor, $slot);
        $prior = $this->journal->latest('notice', $key);
        if ($prior) return $prior['data']['state'];
        $binding = $this->eligible($actor, $runs);
        if ($binding === null) return 'suppressed';
        $this->journal->append($actor, 'notice', $key, Notice::queued($slot, $now) + compact('runs','binding'));
        return 'queued';
    }

    public function dispatch(int $actor, DateTimeImmutable $now): string
    {
        $this->reports->permit($actor);
        $slot = Schedule::today($now);
        $key = $this->key($actor, $slot);
        $this->expire($actor, $slot, $now);
        $claim = $this->access->transaction(function () use ($actor, $now, $key) {
            $this->reports->permit($actor);
            $last = $this->journal->latest('notice', $key)['data'] ?? null;
            if (!$last) return ['state'=>'none'];
            $eligible = false;
            if (in_array($last['state'], ['queued','failed'], true)) {
                $binding = $this->eligible($actor, $last['runs']);
                $eligible = $binding !== null && hash_equals($last['binding'] ?? '', $binding);
            }
            $next = Notice::claim($last, $now, $eligible);
            if (!$next) return ['state'=>$last['state']];
            $this->journal->append($actor, 'notice', $key, $next);
            return $next;
        });
        // Only the worker that committed this attempt receives the token.
        if ($claim['state'] !== 'sending' || !isset($claim['attempt'])) return $claim['state'];
        try {
            $status = ($this->fakeSend)($claim['attempt'], Notice::message());
            if (!in_array($status, ['accepted','failed'], true)) $status = 'unknown';
        } catch (Throwable) {
            $status = 'unknown';
        }
        return $this->record($actor, $key, $claim['attempt'], $status, $now);
    }

    private function expire(int $actor, string $today, DateTimeImmutable $now): void
    {
        $latest = [];
        foreach ($this->journal->events('notice') as $event) {
            if ($event['actor_id'] === $actor && $event['data']['slot'] < $today) {
                $latest[$event['data']['slot']] = $event['data']['state'];
            }
        }
        foreach ($latest as $slot => $state) {
            if (!in_array($state, ['queued','sending','failed'], true)) continue;
            $key = $this->key($actor, $slot);
            $this->access->transaction(function () use ($actor, $key, $now) {
                $this->reports->permit($actor);
                $prior = $this->journal->latest('notice', $key)['data'];
                $next = Notice::claim($prior, $now, false);
                if ($next) $this->journal->append($actor, 'notice', $key, $next);
            });
        }
    }

    /** Internal synthetic receipt contract. Signing covers slot, opaque attempt and outcome. */
    public function callback(int $actor, string $slot, string $attempt, string $status, string $signature, DateTimeImmutable $now): string
    {
        if (!Notice::validReceipt($slot, $attempt, $status, $signature, $this->fakeSigningKey)) {
            throw new RuntimeException('Invalid synthetic delivery receipt.');
        }
        return $this->record($actor, $this->key($actor, $slot), $attempt, $status, $now);
    }

    private function record(int $actor, string $key, string $attempt, string $status, DateTimeImmutable $now): string
    {
        return $this->access->transaction(function () use ($actor, $key, $attempt, $status, $now) {
            $this->reports->permit($actor);
            $prior = $this->journal->latest('notice', $key)['data'] ?? null;
            if (!$prior || !hash_equals($prior['attempt'], $attempt)) throw new RuntimeException('Unmatched delivery receipt.');
            $next = Notice::outcome($prior, $status, $attempt, $now);
            if (!$next) return $prior['state'];
            $this->journal->append($actor, 'notice', $key, $next);
            return $next['state'];
        });
    }
}
