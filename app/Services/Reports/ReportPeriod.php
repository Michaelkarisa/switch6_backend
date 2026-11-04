<?php

namespace App\Services\Reports;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The date range a report covers, plus the arithmetic reports need on it: the equal-length period just before
 * (for "vs previous period"), and bucketing daily numbers into days / weeks / months with gaps filled in.
 * Plain PHP (no framework) so it can be tested on its own.
 */
final class ReportPeriod
{
    public const MAX_DAYS  = 366;
    public const INTERVALS = ['day', 'week', 'month'];

    private function __construct(
        public readonly DateTimeImmutable $from,     // first day (00:00)
        public readonly DateTimeImmutable $to,       // last day  (00:00)
        public readonly string $interval,
    ) {}

    /** Defaults to the last 30 days ending today. A future end date is clamped to today. */
    public static function make(?string $from, ?string $to, ?string $interval, ?DateTimeImmutable $now = null): self
    {
        $today = ($now ?? new DateTimeImmutable('now'))->setTime(0, 0);

        $end   = $to   ? self::parseDay($to, 'to')     : $today;
        $start = $from ? self::parseDay($from, 'from') : $end->modify('-29 days');

        if ($end > $today) {
            $end = $today;
        }
        if ($start > $end) {
            throw new InvalidArgumentException('The start date must be on or before the end date (and not in the future).');
        }

        $days = (int) $start->diff($end)->days + 1;
        if ($days > self::MAX_DAYS) {
            throw new InvalidArgumentException('Reports can cover at most ' . self::MAX_DAYS . ' days at a time.');
        }

        $interval = $interval ?: self::autoInterval($days);
        if (! in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException('Interval must be day, week or month.');
        }

        return new self($start, $end, $interval);
    }

    private static function parseDay(string $value, string $field): DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (! $d || $d->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("'{$field}' must be a date like 2026-10-31.");
        }

        return $d;
    }

    public static function autoInterval(int $days): string
    {
        return $days <= 31 ? 'day' : ($days <= 140 ? 'week' : 'month');
    }

    public function days(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }

    /** The period of the same length that ends the day before this one starts. */
    public function previous(): self
    {
        $end   = $this->from->modify('-1 day');
        $start = $end->modify('-' . ($this->days() - 1) . ' days');

        return new self($start, $end, $this->interval);
    }

    public function startSql(): string
    {
        return $this->from->format('Y-m-d 00:00:00');
    }

    public function endSql(): string
    {
        return $this->to->format('Y-m-d 23:59:59');
    }

    /** @return array{0:string,1:string} bindings for "BETWEEN ? AND ?" */
    public function range(): array
    {
        return [$this->startSql(), $this->endSql()];
    }

    private function bucketStart(DateTimeImmutable $d): DateTimeImmutable
    {
        return match ($this->interval) {
            'week'  => $d->modify('-' . ((int) $d->format('N') - 1) . ' days'),   // Monday
            'month' => $d->modify('first day of this month'),
            default => $d,
        };
    }

    private function nextBucket(DateTimeImmutable $d): DateTimeImmutable
    {
        return match ($this->interval) {
            'week'  => $d->modify('+7 days'),
            'month' => $d->modify('first day of next month'),
            default => $d->modify('+1 day'),
        };
    }

    /** @return list<string> bucket start dates (Y-m-d) from the first bucket touching the range to the last */
    public function buckets(): array
    {
        $out = [];
        for ($b = $this->bucketStart($this->from); $b <= $this->to; $b = $this->nextBucket($b)) {
            $out[] = $b->format('Y-m-d');
        }

        return $out;
    }

    /**
     * Sum daily values into buckets, with zero for buckets that had nothing.
     *
     * @param  array<string,float|int>  $daily  'Y-m-d' => value
     * @return list<array{date:string,value:float}>
     */
    public function bucketize(array $daily): array
    {
        $sums = array_fill_keys($this->buckets(), 0.0);

        foreach ($daily as $day => $value) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $day, 0, 10));
            if (! $d || $d < $this->from || $d > $this->to) {
                continue;
            }
            $key = $this->bucketStart($d)->format('Y-m-d');
            $sums[$key] = ($sums[$key] ?? 0.0) + (float) $value;
        }

        $points = [];
        foreach ($sums as $date => $value) {
            $points[] = ['date' => $date, 'value' => round($value, 2)];
        }

        return $points;
    }

    /**
     * Bucket-by-bucket ratio of two daily series (e.g. goals / matches), 0 where the denominator is 0.
     *
     * @param  array<string,float|int>  $numerator
     * @param  array<string,float|int>  $denominator
     * @return list<array{date:string,value:float}>
     */
    public function ratio(array $numerator, array $denominator, float $scale = 1.0): array
    {
        $num = $this->bucketize($numerator);
        $den = $this->bucketize($denominator);

        $points = [];
        foreach ($num as $i => $n) {
            $d = $den[$i]['value'];
            $points[] = ['date' => $n['date'], 'value' => $d > 0 ? round($n['value'] / $d * $scale, 2) : 0.0];
        }

        return $points;
    }

    /** @return array{from:string,to:string,days:int,interval:string,previous_from:string,previous_to:string} */
    public function toArray(): array
    {
        $p = $this->previous();

        return [
            'from'          => $this->from->format('Y-m-d'),
            'to'            => $this->to->format('Y-m-d'),
            'days'          => $this->days(),
            'interval'      => $this->interval,
            'previous_from' => $p->from->format('Y-m-d'),
            'previous_to'   => $p->to->format('Y-m-d'),
        ];
    }
}
