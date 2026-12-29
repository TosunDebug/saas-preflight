<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

use Cron\CronExpression;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class SchedulePreview
{
    /** Simulates cron in UTC minutes, then compares exact local hour/minute pairs. */
    public static function compare(string $cron, array $times, string $zone, string $from, string $to): array
    {
        if (!in_array($zone, DateTimeZone::listIdentifiers(), true)) throw new InvalidArgumentException('INVALID_TIMEZONE');
        $tz = new DateTimeZone($zone);
        $utc = new DateTimeZone('UTC');
        // Calendar iteration is independent of local midnight, which can be skipped.
        $parse = static function (string $date) use ($utc): DateTimeImmutable {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc);
            if (!$d || $d->format('Y-m-d') !== $date) throw new InvalidArgumentException('INVALID_DATE');
            return $d;
        };
        $start = $parse($from); $end = $parse($to);
        if ($end < $start || $start->diff($end)->days > 370) throw new InvalidArgumentException('INVALID_RANGE');
        if (!$times || count($times) > 48) throw new InvalidArgumentException('INVALID_TIMES');
        foreach ($times as $time) {
            if (!is_string($time) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/D', $time)) throw new InvalidArgumentException('INVALID_TIME');
        }
        if (count(array_unique($times)) !== count($times)) throw new InvalidArgumentException('INVALID_TIMES');
        $expression = new CronExpression($cron);
        $expected = []; $matched = []; $extra = [];
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            foreach ($times as $time) $expected[$day->format('Y-m-d').' '.$time] = true;
        }
        // Expand UTC bounds to cover the full local date range across offset changes.
        $cursor = $start->modify('-1 day');
        $finish = $end->modify('+2 days');
        for (; $cursor < $finish; $cursor = $cursor->add(new DateInterval('PT1M'))) {
            $local = $cursor->setTimezone($tz);
            $day = $local->format('Y-m-d');
            if ($day < $from || $day > $to || !$expression->isDue($cursor, $zone)) continue;
            $key = $local->format('Y-m-d H:i');
            $row = ['local'=>$key, 'offset'=>$local->format('P'), 'utc'=>$cursor->format('Y-m-d\TH:i:s\Z')];
            if (isset($expected[$key])) $matched[$key][] = $row;
            else $extra[] = $row;
            if (count($extra) > 20000) throw new InvalidArgumentException('TOO_MANY_OCCURRENCES');
        }
        $missing = []; $repeated = []; $occurrences = [];
        foreach ($expected as $key => $_) {
            $rows = $matched[$key] ?? [];
            if (!$rows) $missing[] = $key;
            if (count($rows) > 1) $repeated[] = ['local'=>$key, 'occurrences'=>$rows];
            array_push($occurrences, ...$rows);
        }
        return ['cron'=>$cron, 'timezone'=>$zone, 'from'=>$from, 'to'=>$to,
            'occurrences'=>$occurrences, 'missing'=>$missing, 'repeated'=>$repeated, 'extra'=>$extra,
            'limitations'=>['UTC-minute cron projection only; Laravel filters, locks, runtime and execution are not evaluated.']];
    }
}
