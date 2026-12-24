<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Export;

use DateTimeInterface;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * One sheet of a workbook. Amounts and days travel as what they are, so they can be added up and
 * sorted there.
 *
 * @phpstan-type Value string|int|Money|DateTimeInterface|null
 */
final readonly class ExportSheet
{
    /** What a workbook allows for the name of a sheet */
    public const int NAME_MAX_LENGTH = 31;

    /**
     * @param  list<string>  $headers  none for a sheet that needs none
     * @param  iterable<list<Value>>  $rows  read once, as they are written: a long sheet is never whole in memory
     * @param  list<list<Value>>  $totals  after the rows, in bold
     *
     * @throws InvalidArgumentException when a workbook would refuse the name
     */
    public function __construct(
        public string $name,
        public array $headers,
        public iterable $rows,
        public array $totals = [],
    ) {
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH || preg_match('#[\\\\/?*:\[\]]#', $name) === 1) {
            throw new InvalidArgumentException('A workbook takes no sheet with that name');
        }
    }
}
