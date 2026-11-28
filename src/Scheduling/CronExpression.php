<?php

declare(strict_types=1);

namespace Exhaust\Scheduling;

/**
 * Evaluates standard 5-field cron expressions: minute hour day-of-month month day-of-week.
 *
 * Supports *, numbers, ranges (1-5), steps (*\/5, 10-30/10), lists (1,15,30)
 * and day-of-week 0-7 (0 and 7 = Sunday). As in cron, when both day fields
 * are restricted a day matches if either one matches.
 */
final class CronExpression
{
    /** Bounds of each field */
    private const BOUNDS = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];

    /**
     * Tells whether an expression is due at a given minute.
     *
     * @param string $expression e.g. '*\/5 * * * *'
     * @param \DateTimeInterface $at the minute to check (seconds ignored)
     * @return bool
     * @throws \InvalidArgumentException when the expression is malformed
     */
    public static function isDue(string $expression, \DateTimeInterface $at): bool
    {
        $fields = preg_split('/\s+/', trim($expression));
        if ($fields === false || count($fields) !== 5) {
            throw new \InvalidArgumentException("Cron expression '{$expression}' must have 5 fields");
        }

        $values = [
            (int) $at->format('i'),
            (int) $at->format('G'),
            (int) $at->format('j'),
            (int) $at->format('n'),
            (int) $at->format('w'),
        ];

        foreach ([0, 1, 3] as $i) {
            if (!self::fieldMatches($fields[$i], $values[$i], $i)) {
                return false;
            }
        }

        $domMatches = self::fieldMatches($fields[2], $values[2], 2);
        $dowMatches = self::fieldMatches($fields[4], $values[4], 4) || ($values[4] === 0 && self::fieldMatches($fields[4], 7, 4));

        if ($fields[2] !== '*' && $fields[4] !== '*') {
            return $domMatches || $dowMatches;
        }
        return $domMatches && $dowMatches;
    }

    /**
     * Validates an expression.
     *
     * @param string $expression
     * @return bool
     */
    public static function isValid(string $expression): bool
    {
        try {
            self::isDue($expression, new \DateTimeImmutable());
            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Tells whether one field matches a value.
     *
     * @param string $field e.g. '1-10/2,30'
     * @param int $value
     * @param int $index field position (0 = minute ... 4 = day of week)
     * @return bool
     * @throws \InvalidArgumentException on a malformed field
     */
    private static function fieldMatches(string $field, int $value, int $index): bool
    {
        [$min, $max] = self::BOUNDS[$index];

        foreach (explode(',', $field) as $part) {
            [$range, $step] = array_pad(explode('/', $part, 2), 2, null);
            $step = $step === null ? 1 : self::number($step, 1, $max, $part);

            if ($range === '*') {
                [$from, $to] = [$min, $max];
            } elseif (str_contains($range, '-')) {
                [$a, $b] = explode('-', $range, 2);
                [$from, $to] = [self::number($a, $min, $max, $part), self::number($b, $min, $max, $part)];
            } else {
                $from = self::number($range, $min, $max, $part);
                $to = $step > 1 ? $max : $from;
            }

            if ($value >= $from && $value <= $to && ($value - $from) % $step === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Parses a number of a field and checks its bounds.
     *
     * @param string $raw
     * @param int $min
     * @param int $max
     * @param string $part for the error message
     * @return int
     * @throws \InvalidArgumentException when not a number in bounds
     */
    private static function number(string $raw, int $min, int $max, string $part): int
    {
        if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException("Invalid cron field '{$part}'");
        }
        return (int) $raw;
    }
}
