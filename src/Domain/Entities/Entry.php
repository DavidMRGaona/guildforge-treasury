<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;

/**
 * One line of the ledger: money that came in, went out or moved, on a day, through an account. The
 * amount is always above zero; what it does to the account is worked out from its kind, the other
 * way round when it is a reversal.
 */
final readonly class Entry
{
    /** 999.999,99 €: far more than an association moves at once, and still stops a slip of the keys */
    public const int MAX_CENTS = 99_999_999;

    public const int CONCEPT_MAX_LENGTH = 200;

    public const int COUNTERPARTY_MAX_LENGTH = 150;

    public const int NOTES_MAX_LENGTH = 1000;

    public string $concept;

    public ?string $counterparty;

    public ?string $notes;

    /**
     * @param  string|null  $toAccountId  where a transfer goes; it comes from $accountId
     * @param  EquityMovement|null  $movement  only for one of equity
     * @param  string|null  $reversesEntryId  the entry this one undoes, whole or in part
     * @param  string|null  $activityId  what it was for, only for income and expenses
     * @param  GrantShareList  $grants  the part of it that is of each grant, only for income and expenses
     * @param  string|null  $paymentId  the payment of another module it comes from; it never changes
     * @param  SettledPending|null  $settles  what it settles of something pending, only for income and expenses;
     *                                        of a reversal, what it leaves pending again
     *
     * @throws InvalidArgumentException when something in it does not go with its kind, the amount is
     *                                  not above zero or is past the cap, or a text is too long
     */
    public function __construct(
        public string $id,
        public string $fiscalYearId,
        public EntryKind $kind,
        public DateTimeImmutable $occurredOn,
        public string $accountId,
        public Money $amount,
        string $concept,
        public ?string $toAccountId = null,
        public ?string $categoryId = null,
        public ?EquityMovement $movement = null,
        ?string $counterparty = null,
        ?string $notes = null,
        public ?string $reversesEntryId = null,
        public ?string $createdBy = null,
        public ?string $activityId = null,
        public GrantShareList $grants = new GrantShareList,
        public ?string $paymentId = null,
        public ?SettledPending $settles = null,
    ) {
        if (! $amount->isPositive() || $amount->cents > self::MAX_CENTS) {
            throw new InvalidArgumentException('An entry is above zero and up to the cap');
        }

        $isTransfer = $kind === EntryKind::Transfer;

        if ($isTransfer !== ($toAccountId !== null) || $toAccountId === $accountId) {
            throw new InvalidArgumentException('A transfer, and only that, goes to another account');
        }

        if ($isTransfer === ($categoryId !== null)) {
            throw new InvalidArgumentException('Every entry but a transfer has a category');
        }

        if (($kind === EntryKind::Equity) !== $movement instanceof EquityMovement) {
            throw new InvalidArgumentException('An entry of equity, and only that, says which movement it is');
        }

        if ($paymentId !== null && $kind !== EntryKind::Income) {
            throw new InvalidArgumentException('A payment received is an income');
        }

        if ($activityId !== null && ! $kind->takesActivity()) {
            throw new InvalidArgumentException('Only income and expenses are of an activity');
        }

        if ($grants->total()->cents > $amount->cents || array_any($grants->shares, fn (GrantShare $share): bool => ! in_array($share->kind, $this->shareKinds(), true))) {
            throw new InvalidArgumentException('An entry is shared as its kind allows, and never more than there is of it');
        }

        // What came in of a grant is never pending: its own figures say it
        if ($settles instanceof SettledPending && (! $kind->takesActivity() || ! $grants->maySettle())) {
            throw new InvalidArgumentException('Only income and expenses settle something pending, and never money that came in of a grant');
        }

        $this->concept = $this->text($concept, self::CONCEPT_MAX_LENGTH) ?? throw new InvalidArgumentException('An entry says what it is');
        $this->counterparty = $this->text($counterparty, self::COUNTERPARTY_MAX_LENGTH);
        $this->notes = $this->text($notes, self::NOTES_MAX_LENGTH);

        if ($reversesEntryId !== null && $this->notes === null) {
            throw new InvalidArgumentException('A reversal says why in its notes');
        }
    }

    public function isReversal(): bool
    {
        return $this->reversesEntryId !== null;
    }

    /**
     * Whether it follows a payment of another module rather than being written by hand
     */
    public function isAutomatic(): bool
    {
        return $this->paymentId !== null;
    }

    /**
     * What it may be for a grant; nothing when no grant takes it, as one that follows its source: its
     * amount changes, or it goes, without asking about any share. The one place that says so: what the
     * panel offers (TreasuryEntryModel::takingShares()) says the same.
     *
     * @return list<GrantShareKind>
     */
    public function shareKinds(): array
    {
        return $this->isAutomatic() ? [] : GrantShareKind::of($this->kind);
    }

    /**
     * The same one, shared otherwise
     */
    public function sharedAs(GrantShareList $grants): self
    {
        return $this->copy($grants, $this->settles);
    }

    /**
     * The same one, settling something pending or nothing
     */
    public function settling(?SettledPending $settles): self
    {
        return $this->copy($this->grants, $settles);
    }

    /**
     * Through the constructor, so what it may not be is refused
     */
    private function copy(GrantShareList $grants, ?SettledPending $settles): self
    {
        return new self(
            id: $this->id,
            fiscalYearId: $this->fiscalYearId,
            kind: $this->kind,
            occurredOn: $this->occurredOn,
            accountId: $this->accountId,
            amount: $this->amount,
            concept: $this->concept,
            toAccountId: $this->toAccountId,
            categoryId: $this->categoryId,
            movement: $this->movement,
            counterparty: $this->counterparty,
            notes: $this->notes,
            reversesEntryId: $this->reversesEntryId,
            createdBy: $this->createdBy,
            activityId: $this->activityId,
            grants: $grants,
            paymentId: $this->paymentId,
            settles: $settles,
        );
    }

    /**
     * What it adds to its account, below zero when it takes money out. A transfer adds the opposite
     * to the account it goes to.
     */
    public function effect(): Money
    {
        $isMoneyIn = match ($this->kind) {
            EntryKind::Income => true,
            EntryKind::Expense, EntryKind::Transfer => false,
            EntryKind::Equity => $this->movement?->isMoneyIn() === true,
        };

        return $isMoneyIn === $this->isReversal() ? Money::zero()->minus($this->amount) : $this->amount;
    }

    /**
     * What it settles of something pending, with the sign of its effect
     */
    public function settled(): Money
    {
        $amount = $this->settles->amount ?? Money::zero();

        return $this->effect()->isNegative() ? Money::zero()->minus($amount) : $amount;
    }

    /**
     * What of an entry may settle something pending: all of it, or only what is given back of a grant.
     * The interest paid with it was never pending, and what was not left of the grant when the first year
     * opened was not either, which PendingSettling knows.
     */
    public static function amountThatSettles(Money $amount, GrantShareList $grants): Money
    {
        return $grants->repaid()->isPositive() ? $grants->repaid() : $amount;
    }

    /**
     * Whether it settles more than it is worth: nothing is left pending though less was paid
     */
    public function settlesForLess(): bool
    {
        return $this->settles instanceof SettledPending && $this->settles->amount->cents > self::amountThatSettles($this->amount, $this->grants)->cents;
    }

    /**
     * What counts in the result of its year: all it does but what settles something pending, which
     * counted already. Money moved and movements of equity never do.
     */
    public function counted(): Money
    {
        return $this->kind->takesActivity() ? $this->effect()->minus($this->settled()) : Money::zero();
    }

    /**
     * What it adds to one account, whichever of its two it is; nothing to any other
     */
    public function effectOn(string $accountId): Money
    {
        return match ($accountId) {
            $this->accountId => $this->effect(),
            $this->toAccountId => Money::zero()->minus($this->effect()),
            default => Money::zero(),
        };
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([
            $this->kind->value, $this->occurredOn->format('Y-m-d'), $this->accountId, $this->toAccountId, $this->amount->cents,
            $this->categoryId, $this->movement?->value, $this->concept, $this->counterparty, $this->notes, $this->activityId,
            $this->grants->state(), $this->settles?->pendingId, $this->settles?->amount->cents,
        ]));
    }

    /**
     * What changes from this entry to another; to none when it is deleted
     *
     * @param  array<string, string>  $names  of accounts, categories, activities, grants and pendings, by id
     * @return list<FieldChange>
     */
    public function changesTo(?self $after, array $names): array
    {
        return [...FieldChange::real([
            new FieldChange('kind', $this->kind->value, $after?->kind->value),
            new FieldChange('occurred_on', $this->occurredOn->format('Y-m-d'), $after?->occurredOn->format('Y-m-d')),
            FieldChange::ofOne('account', $this->accountId, $after?->accountId, $names),
            FieldChange::ofOne('to_account', $this->toAccountId, $after?->toAccountId, $names),
            new FieldChange('amount', (string) $this->amount->cents, $after instanceof self ? (string) $after->amount->cents : null),
            FieldChange::ofOne('category', $this->categoryId, $after?->categoryId, $names),
            FieldChange::ofOne('activity', $this->activityId, $after?->activityId, $names),
            new FieldChange('movement', $this->movement?->value, $after?->movement?->value),
            new FieldChange('concept', $this->concept, $after?->concept),
            new FieldChange('counterparty', $this->counterparty, $after?->counterparty),
            new FieldChange('notes', $this->notes, $after?->notes),
            FieldChange::ofOne('settles_pending', $this->settles?->pendingId, $after?->settles?->pendingId, $names),
            new FieldChange('settled_amount', $this->centsOf($this->settles), $this->centsOf($after?->settles)),
        ]), ...$this->grants->changesTo($after->grants ?? new GrantShareList, $names)];
    }

    private function centsOf(?SettledPending $settles): ?string
    {
        return $settles instanceof SettledPending ? (string) $settles->amount->cents : null;
    }

    /**
     * Without surrounding spaces; blank is none
     */
    private function text(?string $text, int $maxLength): ?string
    {
        $text = CatalogueName::normalise((string) $text);

        if (mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException('A text of an entry is longer than it may be');
        }

        return $text === '' ? null : $text;
    }
}
