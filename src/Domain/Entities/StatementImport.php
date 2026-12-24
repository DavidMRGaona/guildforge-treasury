<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * A file of the bank, imported: what it was of, never its name nor its contents
 */
final readonly class StatementImport
{
    /**
     * @param  Money|null  $opening  at the end of the day before the first; null when the bank does not say it
     * @param  Money|null  $closing  after the last movement
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public StatementFormat $format,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public ?Money $opening,
        public ?Money $closing,
        public ?string $importedBy,
    ) {}

    /**
     * What the history says of it, when it is imported and when it is undone
     *
     * @return list<FieldChange>
     */
    public function changes(string $accountName, int $lines, bool $isUndone = false): array
    {
        $said = [
            'account' => $accountName,
            'statement_from' => $this->from->format('Y-m-d'),
            'statement_to' => $this->to->format('Y-m-d'),
            'statement_format' => $this->format->value,
            'statement_lines' => (string) $lines,
            'statement_closing' => $this->closing instanceof Money ? (string) $this->closing->cents : null,
        ];

        return FieldChange::real(array_map(
            static fn (string $field, ?string $value): FieldChange => $isUndone ? new FieldChange($field, $value, null) : new FieldChange($field, null, $value),
            array_keys($said),
            $said,
        ));
    }
}
