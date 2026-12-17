<?php
declare(strict_types=1);

namespace Tivoli\Service;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PDOException;
use RuntimeException;
use Tivoli\Repository\AccessRepository;
use Tivoli\Repository\OwnerReports;
use Tivoli\Repository\ReceiptAccounting;
use Tivoli\Security\PermissionDenied;

/** Completed calendar days only. The endpoint enforces designated-owner and report access. */
final class OwnerBriefing
{
    private const MEASURES = ['payments_minor','receipt_count','expenses_minor','occupied_rooms','arrivals','departures'];

    public function __construct(private readonly AccessRepository $repo) {}

    public function read(DateTimeImmutable $now): array
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        try {
            return $this->snapshot(fn() => $this->figures($now));
        } catch (PDOException) {
            return self::project(self::dates($now), []);
        }
    }

    /** Keep the figures and the open cases on the same side of any concurrent posting. */
    public function combined(AccessService $access, int $actor, array $config, DateTimeImmutable $now): array
    {
        if ($access->repo !== $this->repo) throw new LogicException('The briefing requires one repository.');
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $clock = $now->format('Y-m-d H:i:s');
        [$privileges, $cases, $figures] = $this->snapshot(function () use ($access, $actor, $config, $now, $clock) {
            $privileges = $this->repo->privileges($actor);
            if ($actor < 1 || !in_array('reports.view', $privileges, true)) {
                throw new PermissionDenied('Report access is required.');
            }
            // The case reader verifies the active designated owner inside this transaction.
            $cases = (new OwnerBriefingCases($access, $clock, $config))->read($actor);
            return [$privileges, $cases, $this->figures($now)];
        });

        // Check fresh grants outside the repeatable-read snapshot before releasing either result.
        $sources = new ReminderSources($access, $clock, $config);
        if ($sources->owner() !== $actor || !$sources->active($actor)
            || array_diff($privileges, $this->repo->privileges($actor))) {
            throw new PermissionDenied('Owner access changed. Refresh the briefing.');
        }
        return compact('figures', 'cases');
    }

    private function snapshot(callable $read): array
    {
        $db = $this->repo->db;
        if ($db->inTransaction()) throw new LogicException('Open the briefing outside a business transaction.');
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            if (!$db->inTransaction()) throw new RuntimeException('The briefing snapshot is unavailable.');
            $result = $read();
            if (!$db->inTransaction()) throw new RuntimeException('The briefing snapshot ended early.');
        } finally {
            if ($db->inTransaction() && !$db->rollBack()) throw new RuntimeException('Could not close the briefing snapshot.');
        }
        return $result;
    }

    private static function dates(DateTimeImmutable $now): array
    {
        return [
            'yesterday'=>$now->modify('-1 day')->format('Y-m-d'),
            'previous'=>$now->modify('-8 days')->format('Y-m-d'),
        ];
    }

    private function figures(DateTimeImmutable $now): array
    {
        $dates = self::dates($now);
        $reports = new OwnerReports($this->repo);
        $finance = ReceiptAccounting::installed($this->repo);
        $data = [];
        foreach ($dates as $key => $date) {
            $filters = OwnerReports::filters(['view'=>'daily','end'=>$date], $now);
            $data[$key] = $reports->briefing($filters, $finance);
        }
        return self::project($dates, $data);
    }

    private static function project(array $dates, array $data): array
    {
        $yesterday = self::day($dates['yesterday'], $data['yesterday'] ?? []);
        $previous = self::day($dates['previous'], $data['previous'] ?? []);
        $change = [];
        foreach (self::MEASURES as $key) {
            $change[$key] = self::difference($yesterday[$key], $previous[$key]);
        }
        $change['channels'] = null;
        if ($yesterday['channels'] !== null && $previous['channels'] !== null) {
            foreach ($yesterday['channels'] as $method => $amount) {
                $change['channels'][$method] = self::difference($amount, $previous['channels'][$method]);
            }
        }
        return compact('yesterday','previous','change');
    }

    private static function day(string $date, array $data): array
    {
        $warnings = [];
        $stays = $data['stays'][0] ?? [];
        $rooms = self::integer($stays['occupied_rooms'] ?? null);
        $arrivals = self::integer($stays['arrivals'] ?? null);
        $departures = self::integer($stays['departures'] ?? null);
        if ($rooms === null || $arrivals === null || $departures === null) {
            $warnings[] = 'Some stay figures are unavailable.';
        } elseif (self::integer($stays['occupied_stays'] ?? null) > $rooms) {
            $warnings[] = 'Overlapping stays were recorded. Each occupied room counts once.';
        }
        $expenses = self::integer($data['expenses'][0]['minor'] ?? null);
        if ($expenses === null) $warnings[] = 'Posted expenses are unavailable.';

        [$payments, $count, $channels] = self::receipts($data['methods'] ?? null);
        $scope = null;
        if ($payments === null) {
            $warnings[] = 'Recorded payments and payment methods are unavailable.';
        } else {
            $scope = $data['finance'] ? 'all' : 'guest_only';
            if (!$data['finance']) $warnings[] = 'Only guest payments are included. Finance adjustments are unavailable.';
        }
        return [
            'date'=>$date, 'payments_minor'=>$payments, 'receipt_count'=>$count, 'channels'=>$channels,
            'receipt_scope'=>$scope, 'expenses_minor'=>$expenses, 'occupied_rooms'=>$rooms,
            'arrivals'=>$arrivals, 'departures'=>$departures, 'warnings'=>$warnings,
        ];
    }

    /** Receipt entries include posted correction legs, exactly as on the dashboard. */
    private static function receipts(?array $rows): array
    {
        $unavailable = [null, null, null];
        if ($rows === null) return $unavailable;
        $total = $entries = 0;
        $channels = array_fill_keys(array_keys(OwnerReports::METHODS), 0);
        foreach ($rows as $row) {
            $method = $row['method'] ?? '';
            $amount = self::integer($row['minor'] ?? null);
            $count = self::integer($row['entries'] ?? null);
            if (!isset($channels[$method]) || $amount === null || $count === null || $count < 1) return $unavailable;
            $total = self::add($total, $amount);
            $entries = self::add($entries, $count);
            if ($total === null || $entries === null) return $unavailable;
            $channels[$method] = $amount;
        }
        return [$total, $entries, $channels];
    }

    // PDO may return DECIMAL aggregates as strings. Reject lossy casts and values unsafe to display.
    private static function integer(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $number = (int)$value;
        return (string)$number === (string)$value && $number !== PHP_INT_MIN ? $number : null;
    }

    private static function add(int $a, int $b): ?int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a <= PHP_INT_MIN - $b)) return null;
        return $a + $b;
    }

    private static function difference(?int $a, ?int $b): ?int
    {
        return $a === null || $b === null ? null : self::add($a, -$b);
    }
}
