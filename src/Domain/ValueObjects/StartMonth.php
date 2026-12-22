<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The month every fiscal year of the association starts in, on its first day: January, or the one
 * its statutes set
 */
final readonly class StartMonth
{
    public const int DEFAULT = 1;

    /** The first fiscal year may start this many years before the one under way… */
    private const int YEARS_BACK = 5;

    /** …and this many after it */
    private const int YEARS_AHEAD = 1;

    private function __construct(public int $value) {}

    /**
     * @throws InvalidArgumentException when there is no such month
     */
    public static function of(int $month): self
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('A month goes from 1 to 12');
        }

        return new self($month);
    }

    /**
     * The first day of the twelve months that hold that day
     */
    public function yearUnderWay(DateTimeImmutable $day): DateTimeImmutable
    {
        $year = (int) $day->format('Y');

        return $this->startIn((int) $day->format('n') >= $this->value ? $year : $year - 1);
    }

    /**
     * The days the first fiscal year may start on, the earliest first
     *
     * @return list<DateTimeImmutable>
     */
    public function firstYearStarts(DateTimeImmutable $today): array
    {
        $current = (int) $this->yearUnderWay($today)->format('Y');

        return array_map($this->startIn(...), range($current - self::YEARS_BACK, $current + self::YEARS_AHEAD));
    }

    private function startIn(int $year): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $this->value));
    }
}
