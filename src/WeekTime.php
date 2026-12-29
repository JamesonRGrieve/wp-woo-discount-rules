<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooDiscountRules;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * A stretch of every week, by the shop's clock: from a day and time on, for at most a day. As text, "fri 17:00-19:00";
 * an end that isn't after the start is on the next day ("sat 22:00-02:00", and "sun 00:00-00:00" is all of Sunday).
 */
final readonly class WeekTime
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    private const HOUR = 60;
    private const DAY = 1440;
    private const WEEK = 10080;

    /**
     * @param int $day 1 (Monday) to 7 (Sunday)
     * @param int $start minutes after midnight
     * @param int $minutes how long it lasts
     */
    public function __construct(
        public int $day,
        public int $start,
        public int $minutes,
    ) {
        if ($day < 1 || $day > count(self::DAYS) || $start < 0 || $start >= self::DAY || $minutes < 1 || $minutes > self::DAY) {
            throw new InvalidArgumentException("A time of the week is on day 1 to 7, starts within the day and lasts at most a day; got day {$day}, minute {$start}, {$minutes} minutes.");
        }
    }

    /** Whether $now, by its own clock, is in it. */
    public function has(DateTimeInterface $now): bool
    {
        $minute = ((int) $now->format('N') - 1) * self::DAY + (int) $now->format('G') * self::HOUR + (int) $now->format('i');

        return ($minute - ($this->day - 1) * self::DAY - $this->start + self::WEEK) % self::WEEK < $this->minutes;
    }

    /**
     * @throws InvalidArgumentException when it isn't a time of the week
     */
    public static function parse(string $text): self
    {
        $day = preg_match('/^([a-z]{3}) +([01]\d|2[0-3]):([0-5]\d) *- *([01]\d|2[0-3]):([0-5]\d)$/', strtolower(trim($text)), $match) === 1 ? array_search($match[1], self::DAYS, true) : false;
        if ($day === false) {
            throw new InvalidArgumentException(sprintf('"%s" is not a time of the week: expected "fri 17:00-19:00".', trim($text)));
        }
        $start = (int) $match[2] * self::HOUR + (int) $match[3];
        $end = (int) $match[4] * self::HOUR + (int) $match[5];

        return new self($day + 1, $start, $end > $start ? $end - $start : $end - $start + self::DAY);
    }

    /**
     * One a line; blank lines are skipped.
     *
     * @return list<self>
     * @throws InvalidArgumentException naming the line that can't be read
     */
    public static function parseLines(string $text): array
    {
        return array_map(self::parse(...), array_values(array_filter(preg_split('/\R/', $text) ?: [], static fn(string $line): bool => trim($line) !== '')));
    }

    public function format(): string
    {
        $end = ($this->start + $this->minutes) % self::DAY;

        return sprintf('%s %02d:%02d-%02d:%02d', self::DAYS[$this->day - 1], intdiv($this->start, self::HOUR), $this->start % self::HOUR, intdiv($end, self::HOUR), $end % self::HOUR);
    }
}
