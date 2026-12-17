<?php
declare(strict_types=1);

namespace Tivoli\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use Tivoli\Domain\Stay\StayRules;
use Tivoli\Repository\OwnerReports;
use UnexpectedValueException;

/** Only the aggregates in Dashboard > Daily Overview may leave this boundary. */
final class DailySummary
{
    public static function filters(string $query, DateTimeImmutable $now): array
    {
        // PHP collapses duplicate query keys. Parse this one optional parameter before that happens.
        if ($query !== '' && !preg_match('/\Adate=(\d{4}-\d{2}-\d{2})\z/', $query, $match)) {
            throw new InvalidArgumentException('Use one date in YYYY-MM-DD format.');
        }
        return OwnerReports::filters(['view'=>'daily', 'end'=>$match[1] ?? $now->format('Y-m-d')], $now);
    }

    private static function amount(int|string $minor): string
    {
        if ((string)(int)$minor !== (string)$minor || (int)$minor === PHP_INT_MIN) {
            throw new UnexpectedValueException('Amount outside the supported range.');
        }
        return StayRules::decimal((int)$minor);
    }

    public static function project(array $filters, array $data): array
    {
        $current = $filters['end'] === $filters['today'];
        $rooms = $data['rooms'];
        $occupied = $conflicts = 0;
        foreach ($rooms as $room) {
            $expected = $room['status'] === 'occupied' ? 1 : 0;
            $occupied += $expected;
            if ((int)$room['active'] !== $expected) ++$conflicts;
        }
        $charges = $data['roomCharges'];
        $differences = $data['pending'] === null ? null : (int)$data['pending'];
        return [
            'date'=>$filters['end'], 'timezone'=>'Africa/Accra', 'currency'=>'GHS',
            'occupancy_basis'=>$current ? 'current' : 'end_of_day',
            'occupied_rooms'=>$current && !$rooms ? null : $occupied,
            'total_rooms'=>$current && $rooms ? count($rooms) : null,
            'payments_recorded'=>self::amount($data['payment']['minor']),
            'receipt_count'=>(int)$data['payment']['count'],
            'receipt_scope'=>$data['finance'] ? 'all' : 'guest_only',
            'room_charges_at_departure'=>$charges === null ? null : self::amount($charges['minor']),
            'departure_snapshots'=>$charges === null ? null : (int)$charges['count'],
            'arrivals'=>(int)$data['stayCounts']['arrivals'],
            'departures'=>(int)$data['stayCounts']['departures'],
            'room_conflicts'=>$conflicts, 'momo_differences'=>$differences,
            'review_items'=>$conflicts + ($differences ?? 0),
        ];
    }
}
