<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use Closure;
use Tivoli\Service\AccessService;
use Tivoli\Service\ReminderService;

/** Separate assurance approval is required even if ordinary reminders are enabled. */
final class NoticeConsent
{
    /**
     * The approval reader is trusted local state, never request fields or a provider call.
     * Read it again on each claim so an opt-out can cancel work queued by an earlier worker.
     */
    public static function fromReminders(AccessService $access, string $channel, Closure $approval): Closure
    {
        return static function (int $actor) use ($access, $channel, $approval): ?string {
            if (!in_array($channel, ['email','whatsapp'], true)) return null;
            SyntheticGuard::verify($access);
            $reminders = new ReminderService($access, null, \access_config());
            if (!$reminders->owner($actor) || !$reminders->sources->active($actor)) return null;
            $prefs = $reminders->prefs($actor);
            $token = $reminders->contactToken($actor, $actor, $channel);
            return self::binding($actor, true, $channel, $approval(), $prefs, $token);
        };
    }

    /** Return only a non-contact fingerprint for comparison with the encrypted queue. */
    public static function binding(int $actor, bool $activeOwner, string $channel, array $approval,
                                   array $prefs, string $contactToken): ?string
    {
        $version = $prefs['version'] ?? null;
        if ($actor < 1 || !$activeOwner || !in_array($channel, ['email','whatsapp'], true)
            || ($approval['approved'] ?? false) !== true || ($approval['opted_out'] ?? true) !== false
            || ($approval['owner_id'] ?? null) !== $actor || ($approval['channel'] ?? null) !== $channel
            || !is_int($version) || $version < 1 || ($approval['version'] ?? null) !== $version
            || ($prefs[$channel] ?? false) !== true || ($prefs[$channel.'_verified'] ?? false) !== true
            || !preg_match('/^[a-f0-9]{64}$/D', $contactToken) || !is_string($approval['contact_token'] ?? null)
            || !hash_equals($approval['contact_token'], $contactToken)) {
            return null;
        }
        if ($channel === 'whatsapp') {
            if (($prefs['consent'] ?? false) !== true || !is_string($prefs['phone'] ?? null)
                || !preg_match('/^\+[1-9][0-9]{7,14}$/D', $prefs['phone'])) return null;
        } elseif (!filter_var($prefs['email_address'] ?? '', FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return hash('sha256', "assurance|$actor|$channel|$version|$contactToken");
    }
}
