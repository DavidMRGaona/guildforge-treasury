<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StatementMove;

/**
 * What importing a file does, line by line
 */
final readonly class StatementPreviewDTO
{
    /**
     * @param  int  $new  how many are imported, the doubtful ones included
     * @param  list<StatementMove>  $doubtful  imported, saying that they may be there already
     * @param  int  $known  passed over, for being there already
     * @param  list<StatementMove>  $unsure  those of $known that could still be another movement: no balance says
     *                                       otherwise, and they are of a day the file may have cut in two
     * @param  int  $beforeStart  passed over: earlier than the first fiscal year, in its opening balances
     * @param  int  $approved  passed over: of a year already approved
     * @param  int  $later  passed over: of a day still to come
     * @param  int  $blocked  imported, and not to be dealt with until their year is open
     * @param  Money|null  $gap  what the last statement ended with is off from what this one starts with
     * @param  list<StatementNotice>  $notices
     * @param  list<int>  $passedOver  the rows below the last movement that is read, which are not
     * @param  int  $matched  fees that went with their line by themselves, once imported
     */
    public function __construct(
        public StatementFormat $format,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public int $new,
        public array $doubtful,
        public int $known,
        public array $unsure,
        public int $beforeStart,
        public int $approved,
        public int $later,
        public int $blocked,
        public ?Money $opening,
        public ?Money $closing,
        public ?Money $gap,
        public array $notices,
        public array $passedOver,
        public int $matched = 0,
    ) {}

    public function withMatched(int $matched): self
    {
        return clone ($this, ['matched' => $matched]);
    }
}
