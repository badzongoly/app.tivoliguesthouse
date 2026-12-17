<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;

/** Each transition is appended under the journal lock. Null means no new event. */
final class Notice
{
    public static function message(): string
    {
        return 'Sign in to Tivoli to review your report.';
    }

    public static function queued(string $slot, DateTimeImmutable $now): array
    {
        return ['slot'=>$slot, 'state'=>'queued', 'at'=>$now->getTimestamp(), 'attempts'=>0, 'attempt'=>''];
    }

    /** Synthetic contract only. Real callbacks need the selected provider's verifier. */
    public static function validReceipt(string $slot, string $attempt, string $status, string $signature, string $key): bool
    {
        return strlen($key) >= 32 && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $slot)
            && preg_match('/^[a-f0-9]{32}$/D', $attempt)
            && in_array($status, ['accepted','delivered','read','failed'], true)
            && hash_equals(hash_hmac('sha256', "$slot|$attempt|$status", $key), $signature);
    }

    public static function claim(array $current, DateTimeImmutable $now, bool $eligible): ?array
    {
        $age = $now->getTimestamp() - $current['at'];
        if ($current['state'] === 'sending' && $age >= 300) {
            // A crash after a durable intent is indistinguishable from a lost reply.
            return self::outcome($current, 'unknown', $current['attempt'], $now);
        }
        if (!in_array($current['state'], ['queued', 'failed'], true)) return null;
        if (!$eligible || $current['slot'] !== Schedule::today($now)) {
            return array_replace($current, ['state'=>'cancelled', 'at'=>$now->getTimestamp()]);
        }
        if ($current['attempts'] >= 3 || ($current['state'] === 'failed' && $age < 600)) return null;
        return array_replace($current, [
            'state'=>'sending', 'at'=>$now->getTimestamp(), 'attempts'=>$current['attempts'] + 1,
            'attempt'=>bin2hex(random_bytes(16)),
        ]);
    }

    public static function outcome(array $current, string $status, string $attempt, DateTimeImmutable $now): ?array
    {
        if ($attempt === '' || !hash_equals($current['attempt'], $attempt)) return null;
        $allowed = match ($current['state']) {
            'sending' => ['accepted','failed','unknown','delivered','read'],
            'unknown' => ['accepted','failed','delivered','read'],
            'accepted' => ['delivered','read','failed'],
            'failed' => ['delivered','read'],
            'delivered' => ['read'],
            default => [],
        };
        if (!in_array($status, $allowed, true)) return null;
        return array_replace($current, ['state'=>$status, 'at'=>$now->getTimestamp()]);
    }
}
