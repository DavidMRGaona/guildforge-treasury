<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\BudgetStatus;
use Modules\Treasury\Domain\ValueObjects\BudgetLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;

/**
 * A version of the budget of a fiscal year or of an activity. While it is a draft its lines change;
 * once approved by the general assembly, or fixed, it stays as it was, with the names the
 * categories had. What comes later is another version.
 */
final readonly class Budget
{
    public const int MINUTES_MAX_LENGTH = 200;

    /** @var array<string, BudgetLine> by category */
    public array $lines;

    /**
     * @param  list<BudgetLine>  $lines
     *
     * @throws InvalidArgumentException when a category is there twice, or what was decided does not
     *                                  go with its status
     */
    public function __construct(
        public string $id,
        public BudgetOwner $owner,
        public int $version,
        public BudgetStatus $status = BudgetStatus::Draft,
        array $lines = [],
        public ?DateTimeImmutable $assemblyOn = null,
        public ?string $minutes = null,
    ) {
        $byCategory = [];

        foreach ($lines as $line) {
            if (isset($byCategory[$line->categoryId])) {
                throw new InvalidArgumentException('A category has one line in a budget');
            }

            if (($line->categoryName === null) !== $this->isDraft()) {
                throw new InvalidArgumentException('What is decided keeps the names of its categories, and only that');
            }

            $byCategory[$line->categoryId] = $line;
        }

        if (($status === BudgetStatus::Approved) !== ($assemblyOn instanceof DateTimeImmutable && $minutes !== null)) {
            throw new InvalidArgumentException('What a general assembly approved says when and in which minutes, and only that');
        }

        if ($status !== BudgetStatus::Draft && ($status === BudgetStatus::Approved) !== ($owner->fiscalYearId !== null)) {
            throw new InvalidArgumentException('The budget of a fiscal year is approved, and that of an activity is fixed');
        }

        $this->lines = $byCategory;
    }

    public function isDraft(): bool
    {
        return $this->status === BudgetStatus::Draft;
    }

    /**
     * @param  list<BudgetLine>  $lines
     */
    public function withLines(array $lines): self
    {
        return new self($this->id, $this->owner, $this->version, $this->status, $lines);
    }

    /**
     * The same one, approved by the general assembly
     *
     * @param  array<string, string>  $names  of the categories, by id
     *
     * @throws InvalidArgumentException when it does not say the minutes, or they are too long
     */
    public function approved(DateTimeImmutable $assemblyOn, string $minutes, array $names): self
    {
        $minutes = CatalogueName::normalise($minutes);

        if ($minutes === '' || mb_strlen($minutes) > self::MINUTES_MAX_LENGTH) {
            throw new InvalidArgumentException('What a general assembly approves says in which minutes');
        }

        return new self($this->id, $this->owner, $this->version, BudgetStatus::Approved, $this->named($names), $assemblyOn, $minutes);
    }

    /**
     * The same one, fixed by the board
     *
     * @param  array<string, string>  $names  of the categories, by id
     */
    public function fixed(array $names): self
    {
        return new self($this->id, $this->owner, $this->version, BudgetStatus::Fixed, $this->named($names));
    }

    /**
     * What tells whether somebody changed it since it was read, the names shown with it included:
     * they are part of what is approved
     *
     * @param  array<string, string>  $names  of the categories, by id
     */
    public function fingerprint(array $names): string
    {
        $lines = array_map(static fn (BudgetLine $line): array => [$line->amount->cents, $line->categoryName ?? $names[$line->categoryId] ?? ''], $this->lines);
        ksort($lines);

        return hash('sha256', serialize([$this->id, $this->version, $this->status->value, $lines]));
    }

    /**
     * What changes in its lines from this version to another; to none when it is deleted
     *
     * @param  array<string, string>  $names  of the categories, by id
     * @return list<FieldChange>
     */
    public function changesTo(?self $after, array $names): array
    {
        $changes = [];

        foreach (array_keys([...$this->lines, ...$after->lines ?? []]) as $categoryId) {
            $cents = static fn (?self $budget): ?string => isset($budget->lines[$categoryId]) ? (string) $budget->lines[$categoryId]->amount->cents : null;
            $changes[] = new FieldChange('budget_amount', $cents($this), $cents($after), $names[$categoryId] ?? null);
        }

        return FieldChange::real($changes);
    }

    /**
     * @param  array<string, string>  $names
     * @return list<BudgetLine>
     */
    private function named(array $names): array
    {
        return array_values(array_map(static fn (BudgetLine $line): BudgetLine => new BudgetLine(
            $line->categoryId,
            $line->amount,
            $names[$line->categoryId] ?? throw new InvalidArgumentException('A category of the budget has no name'),
        ), $this->lines));
    }
}
