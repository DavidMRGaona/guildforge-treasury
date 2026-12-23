<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What an account really held at the end of a day, counted or read from the bank, and what the
 * ledger said when it was checked. It is never edited: another one is made. It enters nothing in
 * the ledger.
 */
final readonly class BalanceCheck
{
    public const int NOTE_MAX_LENGTH = 500;

    public ?string $note;

    /**
     * @param  string|null  $checkedBy  the account of who made it; null once it is not there
     * @param  DateTimeImmutable|null  $checkedAt  the moment it was made; null until it is stored
     *
     * @throws InvalidArgumentException when the balance is past the cap or the note is too long
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $fiscalYearId,
        public DateTimeImmutable $checkedOn,
        public Money $real,
        public Money $book,
        ?string $note,
        public ?string $checkedBy,
        public ?DateTimeImmutable $checkedAt = null,
    ) {
        if (! $real->isWithinCap()) {
            throw new InvalidArgumentException('A balance is up to the cap');
        }

        $trimmed = mb_trim($note ?? '');

        if (mb_strlen($trimmed) > self::NOTE_MAX_LENGTH) {
            throw new InvalidArgumentException('The note is too long');
        }

        $this->note = $trimmed === '' ? null : $trimmed;
    }

    /**
     * What there was over what the ledger said then; below zero when there was less
     */
    public function difference(): Money
    {
        return $this->real->minus($this->book);
    }

    /**
     * What the history keeps of it once deleted. Of who made it, only the account: the name is
     * read when shown
     *
     * @param  string  $accountName  of the treasury account it is of, which may be deleted later
     * @return list<FieldChange>
     */
    public function toldOnDeletion(string $accountName): array
    {
        return FieldChange::real([
            new FieldChange('account', $accountName, null),
            new FieldChange('checked_on', $this->checkedOn->format('Y-m-d'), null),
            new FieldChange('real_balance', (string) $this->real->cents, null),
            new FieldChange('book_balance', (string) $this->book->cents, null),
            new FieldChange('check_note', $this->note, null),
            new FieldChange('checked_by', $this->checkedBy, null),
            new FieldChange('checked_at', $this->checkedAt?->format(DATE_ATOM), null),
        ]);
    }
}
