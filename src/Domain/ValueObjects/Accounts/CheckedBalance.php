<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Whether the balance of an account was checked on the last day of the year, as it was when closed
 */
final readonly class CheckedBalance
{
    /**
     * @param  Money|null  $real  what there really was; none when nobody checked it that day
     */
    public function __construct(
        public string $accountId,
        public string $name,
        public Money $book,
        public ?Money $real,
    ) {}

    public function isSquared(): bool
    {
        return $this->real?->cents === $this->book->cents;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['account_id' => $this->accountId, 'name' => $this->name, 'book_cents' => $this->book->cents, 'real_cents' => $this->real?->cents];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->text('account_id'), $data->text('name'), $data->money('book_cents'), $data->moneyOrNull('real_cents'));
    }
}
