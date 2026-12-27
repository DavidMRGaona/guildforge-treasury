<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\DTOs\GrantExpenseDTO;
use Modules\Treasury\Application\DTOs\GrantMovementDTO;
use Modules\Treasury\Application\DTOs\OtherGrantDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

final readonly class GrantAccount implements GrantAccountInterface
{
    public function __construct(
        private GrantRepositoryInterface $grants,
        private ActivityRepositoryInterface $activities,
        private GrantFiguresInterface $figures,
        private SettlementServiceInterface $settlements,
    ) {}

    public function of(string $grantId): GrantAccountDTO
    {
        $grant = $this->grants->find($grantId) ?? throw GrantNotFoundException::withId($grantId);
        $entries = $this->entries($grant);
        /** @var array<string, string> $collected the grant each one came in of, by entry */
        $collected = TreasuryEntryModel::collectedOfGrants()->whereIn('entries.id', $entries->pluck('id')->all())->pluck('pendings.grant_id', 'entries.id')->all();
        $figures = $this->figures->of($grant->id);
        $expenses = $this->expenses($grant, array_values($entries->where('kind', EntryKind::Expense->value)->all()));
        $otherGrants = $this->otherGrants($grant);
        [$otherIncome, $unshared] = $this->otherIncome([$grant->id, ...array_keys($otherGrants)], array_values($entries->where('kind', EntryKind::Income->value)->where('activity_id', $grant->activityId)->all()), $collected);

        return new GrantAccountDTO(
            grant: $grant,
            activity: $this->activities->names()[$grant->activityId] ?? '',
            figures: $figures,
            expenses: $expenses,
            settlement: $this->costing($this->settlements->ofActivity($grant->activityId)->total, $expenses),
            otherIncome: $otherIncome,
            otherGrants: array_values($otherGrants),
            movements: $this->movements($grant, $figures->receivedBefore, array_values($entries->all()), $collected),
            unshared: $unshared,
            spentElsewhere: $this->spentElsewhere($grant, array_keys($otherGrants)),
        );
    }

    /**
     * Those of its activity, and those of others with something of the grant
     *
     * @return Collection<int, TreasuryEntryModel>
     */
    private function entries(Grant $grant): Collection
    {
        return TreasuryEntryModel::query()
            ->with(['category', 'vouchers', 'grantShares', 'reversals.grantShares'])
            ->whereIn('kind', [EntryKind::Income->value, EntryKind::Expense->value])
            ->where(static fn (Builder $query): Builder => $query
                ->where('activity_id', $grant->activityId)
                ->orWhere(static fn (Builder $query): Builder => $query->ofGrant($grant->id)))
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @param  list<TreasuryEntryModel>  $entries
     * @return list<GrantExpenseDTO>
     */
    private function expenses(Grant $grant, array $entries): array
    {
        $expenses = [];
        foreach ($entries as $entry) {
            $amount = Money::fromCents(-$entry->effect_cents - $this->counted($entry, GrantShareKind::Repaid));
            $shared = $this->counted($entry, GrantShareKind::Spent, $grant->id);
            $isOfActivity = $entry->activity_id === $grant->activityId;

            // Nothing but money given back is no expense, and of another activity only what is of the grant is told
            if ($amount->cents !== 0 && ($isOfActivity || $shared !== 0)) {
                $expenses[] = new GrantExpenseDTO(
                    entryId: $entry->id,
                    paidOn: new DateTimeImmutable($entry->occurred_on->format('Y-m-d')),
                    concept: $entry->concept,
                    categoryId: (string) $entry->category_id,
                    category: (string) $entry->category?->name,
                    isPrize: $entry->category?->is_prize === true,
                    creditor: $entry->counterparty,
                    vouchers: $this->vouchers($entry),
                    amount: $amount,
                    shared: Money::fromCents($shared),
                    sharedLeft: Money::fromCents($entry->spentLeftOf($grant->id)),
                    isOfActivity: $isOfActivity,
                    isReversal: $entry->reverses_entry_id !== null,
                    forgottenVouchers: $entry->forgotten_vouchers,
                );
            }
        }
        // By category, each still by day
        usort($expenses, static fn (GrantExpenseDTO $one, GrantExpenseDTO $other): int => [mb_strtolower($one->category), $one->categoryId] <=> [mb_strtolower($other->category), $other->categoryId]);

        return $expenses;
    }

    /**
     * What came in for the activity and is of none of its grants, by category; and apart, what came in
     * as money of a grant and nobody has said of which: it is of one of them, told already. What
     * settles something pending is of none of them, unless the opening had it to be collected of one.
     *
     * @param  list<string>  $grantIds  those of the activity
     * @param  list<TreasuryEntryModel>  $entries
     * @param  array<string, string>  $collected
     * @return array{array<string, Money>, Money}
     */
    private function otherIncome(array $grantIds, array $entries, array $collected): array
    {
        [$cents, $unshared] = [[], 0];
        foreach ($entries as $entry) {
            if (in_array($collected[$entry->id] ?? null, $grantIds, true)) {
                continue;
            }
            $name = (string) $entry->category?->name;
            $shared = $this->counted($entry, GrantShareKind::Received);
            // Of a grant of another activity it is known which: here it is one more income
            $isOfAGrant = $entry->category?->reserved === ReservedCategory::Grants->value && ! isset($collected[$entry->id]);
            $told = $shared + $entry->settled_cents;
            $unshared += $isOfAGrant ? $entry->effect_cents - $told : 0;
            $rest = $isOfAGrant ? $told : $entry->effect_cents;
            foreach ($grantIds as $grantId) {
                $rest -= $this->counted($entry, GrantShareKind::Received, $grantId);
            }
            $cents[$name] = ($cents[$name] ?? 0) + $rest;
        }
        ksort($cents, SORT_NATURAL | SORT_FLAG_CASE);

        return [array_map(Money::fromCents(...), array_filter($cents, static fn (int $sum): bool => $sum !== 0)), Money::fromCents($unshared)];
    }

    /**
     * What the other grants of the activity pay of expenses that are not of it
     *
     * @param  list<string>  $grantIds
     */
    private function spentElsewhere(Grant $grant, array $grantIds): Money
    {
        return Money::fromCents((int) TreasuryGrantShareModel::query()
            ->whereIn('grant_id', $grantIds)
            ->where('kind', GrantShareKind::Spent->value)
            ->whereHas('entry', static fn (Builder $entries): Builder => $entries->where(static fn (Builder $entries): Builder => $entries->whereNull('activity_id')->orWhere('activity_id', '!=', $grant->activityId)))
            ->sum('counted_cents'));
    }

    /**
     * @return array<string, OtherGrantDTO> by grant
     */
    private function otherGrants(Grant $grant): array
    {
        $grants = TreasuryGrantModel::query()
            ->where('activity_id', $grant->activityId)
            ->whereKeyNot($grant->id)
            ->whereIn('status', GrantStatus::awarded())
            ->orderBy('granter')
            ->orderBy('reference')
            ->get();
        $figures = $this->figures->ofEach(array_values($grants->map(static fn (TreasuryGrantModel $other): string => $other->id)->all()));
        $others = [];
        foreach ($grants as $other) {
            $others[$other->id] = new OtherGrantDTO($other->label(), $figures[$other->id]);
        }

        return $others;
    }

    /**
     * @param  list<TreasuryEntryModel>  $entries
     * @param  array<string, string>  $collected
     * @return list<GrantMovementDTO>
     */
    private function movements(Grant $grant, Money $before, array $entries, array $collected): array
    {
        $movements = $before->isPositive() ? [new GrantMovementDTO(null, '', GrantShareKind::Received, $before)] : [];
        foreach ($entries as $entry) {
            if (($collected[$entry->id] ?? null) === $grant->id) {
                $movements[] = new GrantMovementDTO(new DateTimeImmutable($entry->occurred_on->format('Y-m-d')), $entry->concept, GrantShareKind::Received, Money::fromCents($entry->effect_cents));
            }
            foreach ([GrantShareKind::Received, GrantShareKind::Repaid] as $kind) {
                $cents = $this->counted($entry, $kind, $grant->id);
                if ($cents !== 0) {
                    $movements[] = new GrantMovementDTO(new DateTimeImmutable($entry->occurred_on->format('Y-m-d')), $entry->concept, $kind, Money::fromCents($cents));
                }
            }
        }

        return $movements;
    }

    /**
     * With what the account counts as spent, so both add up to the same: money given back is no cost
     * of the activity, though it was entered as one of it, and what the grant pays of expenses of
     * others is
     *
     * @param  list<GrantExpenseDTO>  $expenses
     */
    private function costing(SettlementDTO $settlement, array $expenses): SettlementDTO
    {
        $costs = [];
        foreach ($expenses as $expense) {
            $costs[$expense->categoryId] = ($costs[$expense->categoryId] ?? Money::zero())->plus($expense->cost());
        }

        $lines = [];
        foreach ($settlement->lines as $line) {
            $actual = $line->type === CategoryType::Expense ? $costs[$line->categoryId] ?? Money::zero() : $line->actual;
            unset($costs[$line->categoryId]);
            if ($line->planned instanceof Money || $actual->cents !== 0) {
                $lines[] = new SettlementLineDTO($line->categoryId, $line->type, $line->line, $line->name, $line->nameNow, $line->planned, $actual);
            }
        }
        foreach (TreasuryCategoryModel::query()->whereKey(array_keys($costs))->get() as $category) {
            $lines[] = new SettlementLineDTO($category->id, CategoryType::Expense, ModelLine::from((string) $category->model_line), $category->name, null, null, $costs[$category->id]);
        }
        usort($lines, static fn (SettlementLineDTO $one, SettlementLineDTO $other): int => $one->position() <=> $other->position());

        return new SettlementDTO($settlement->budget, $lines);
    }

    /**
     * What of an entry is of a grant, or of any, in that way; below zero in a reversal
     */
    private function counted(TreasuryEntryModel $entry, GrantShareKind $kind, ?string $grantId = null): int
    {
        return (int) $entry->grantShares
            ->filter(static fn (TreasuryGrantShareModel $share): bool => $share->kind === $kind->value && ($grantId === null || $share->grant_id === $grantId))
            ->sum('counted_cents');
    }

    private function vouchers(TreasuryEntryModel $entry): VoucherList
    {
        return new VoucherList(array_values($entry->vouchers->map(static fn (TreasuryVoucherModel $voucher): Voucher => $voucher->voucher())->all()));
    }
}
