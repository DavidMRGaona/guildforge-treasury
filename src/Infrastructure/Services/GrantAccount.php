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
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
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
        $expenses = $entries->where('kind', EntryKind::Expense->value);

        return new GrantAccountDTO(
            grant: $grant,
            activity: $this->activities->names()[$grant->activityId] ?? '',
            figures: $this->figures->of($grant->id),
            expenses: $this->expenses($grant, array_values($expenses->all())),
            settlement: $this->withoutRepaid($this->settlements->ofActivity($grant->activityId)->total, array_values($expenses->where('activity_id', $grant->activityId)->all())),
            otherIncome: $this->otherIncome(array_values($entries->where('kind', EntryKind::Income->value)->where('activity_id', $grant->activityId)->all())),
            otherGrants: $this->otherGrants($grant),
            movements: $this->movements($grant, array_values($entries->all())),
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
                ->orWhereHas('grantShares', static fn (Builder $shares): Builder => $shares->where('grant_id', $grant->id)))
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
                $undone = array_sum($entry->reversals->map(fn (TreasuryEntryModel $reversal): int => $this->counted($reversal, GrantShareKind::Spent, $grant->id))->all());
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
                    sharedLeft: Money::fromCents($entry->reverses_entry_id === null ? $shared + (int) $undone : 0),
                    isOfActivity: $isOfActivity,
                );
            }
        }
        // By category, each still by day
        usort($expenses, static fn (GrantExpenseDTO $one, GrantExpenseDTO $other): int => [mb_strtolower($one->category), $one->categoryId] <=> [mb_strtolower($other->category), $other->categoryId]);

        return $expenses;
    }

    /**
     * What came in for the activity and is of no grant
     *
     * @param  list<TreasuryEntryModel>  $entries
     * @return array<string, Money>
     */
    private function otherIncome(array $entries): array
    {
        $cents = [];
        foreach ($entries as $entry) {
            $name = (string) $entry->category?->name;
            $cents[$name] = ($cents[$name] ?? 0) + $entry->effect_cents - $this->counted($entry, GrantShareKind::Received);
        }
        ksort($cents, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map(Money::fromCents(...), array_filter($cents, static fn (int $sum): bool => $sum !== 0));
    }

    /**
     * @return list<OtherGrantDTO>
     */
    private function otherGrants(Grant $grant): array
    {
        $statuses = array_values(array_filter(GrantStatus::cases(), static fn (GrantStatus $status): bool => $status->wasGranted()));

        return array_values(TreasuryGrantModel::query()
            ->where('activity_id', $grant->activityId)
            ->whereKeyNot($grant->id)
            ->whereIn('status', $statuses)
            ->orderBy('granter')
            ->orderBy('reference')
            ->get()
            ->map(fn (TreasuryGrantModel $other): OtherGrantDTO => new OtherGrantDTO($other->label(), $this->figures->of($other->id)))
            ->all());
    }

    /**
     * @param  list<TreasuryEntryModel>  $entries
     * @return list<GrantMovementDTO>
     */
    private function movements(Grant $grant, array $entries): array
    {
        $movements = [];
        foreach ($entries as $entry) {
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
     * Money given back is no cost of the activity, though it was entered as one of it
     *
     * @param  list<TreasuryEntryModel>  $expenses
     */
    private function withoutRepaid(SettlementDTO $settlement, array $expenses): SettlementDTO
    {
        $repaid = [];
        foreach ($expenses as $entry) {
            $category = (string) $entry->category_id;
            $repaid[$category] = ($repaid[$category] ?? 0) + $this->counted($entry, GrantShareKind::Repaid);
        }

        $lines = [];
        foreach ($settlement->lines as $line) {
            $actual = $line->actual->minus(Money::fromCents($repaid[$line->categoryId] ?? 0));
            if ($line->planned instanceof Money || $actual->cents !== 0) {
                $lines[] = new SettlementLineDTO($line->categoryId, $line->type, $line->line, $line->name, $line->nameNow, $line->planned, $actual);
            }
        }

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
        return new VoucherList(array_values($entry->vouchers->map(static fn (TreasuryVoucherModel $voucher): Voucher => new Voucher(
            $voucher->id,
            $voucher->url,
            $voucher->document_number,
            $voucher->issued_on === null ? null : new DateTimeImmutable($voucher->issued_on->format('Y-m-d')),
            $voucher->issuer_tax_id,
        ))->all()));
    }
}
