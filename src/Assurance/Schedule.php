<?php
declare(strict_types=1);

namespace Tivoli\Assurance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Slots use the day the report is due in Ghana, not the last day of the report. */
final class Schedule
{
    public static function today(DateTimeImmutable $clock): string
    {
        return $clock->setTimezone(new DateTimeZone('Africa/Accra'))->format('Y-m-d');
    }

    public static function due(DateTimeImmutable $clock, string $first, string $time, ?string $checkpoint = null): array
    {
        $tz = new DateTimeZone('Africa/Accra');
        $clock = $clock->setTimezone($tz);
        $date = static function (string $ymd) use ($tz): DateTimeImmutable {
            $result = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, $tz);
            if (!$result || $result->format('Y-m-d') !== $ymd || $ymd < '2000-01-04') {
                throw new InvalidArgumentException('Use a valid Ghana calendar date.');
            }
            return $result;
        };
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
            throw new InvalidArgumentException('Choose a valid daily time in Ghana.');
        }
        $next = $date($first);
        if ($checkpoint !== null) {
            $next = max($next, $date($checkpoint)->modify('+1 day'));
        }
        $last = $clock->format('H:i') < $time ? $clock->modify('-1 day') : $clock;
        $days = [];
        for (; $next <= $last && count($days) < 14; $next = $next->modify('+1 day')) {
            $slot = $next->format('Y-m-d');
            $end = $next->modify('-1 day')->format('Y-m-d');
            $kinds = $next->format('N') === '1' ? ['daily', 'weekly'] : ['daily'];
            foreach ($kinds as $kind) {
                $key = substr(hash('sha256', "assurance:scheduled:$kind:$end"), 0, 32);
                $days[$slot][$kind] = compact('end', 'key');
            }
        }
        return ['days'=>$days, 'more'=>$next <= $last];
    }
}
