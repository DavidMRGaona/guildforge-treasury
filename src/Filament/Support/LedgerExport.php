<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use DateTimeInterface;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

/**
 * The entries a list shows, for a spreadsheet, and what they add up to. Neither who paid what another
 * module collected nor the notes and who wrote each entry are in it: a file cannot be put right nor
 * forgotten once it is out.
 *
 * It is read once, in parts, and what it adds up to is worked out meanwhile, from what was written.
 */
final class LedgerExport
{
    private const int PART = 500;

    private int $entries = 0;

    /** @var array<string, int> in cents, by the kind of the entry */
    private array $sums = [];

    /** @var array<string, int> in cents, what is of the grant, by the kind of the share */
    private array $shared = [];

    /**
     * @param  Builder<TreasuryEntryModel>  $query  with the order of the list
     * @param  list<string>  $filters  what the list is filtered by, as it says it
     * @param  string|null  $grantId  the grant it is filtered by: an entry may be of it only in part
     * @param  positive-int  $part  how many entries are read at a time
     */
    public function __construct(
        private readonly Builder $query,
        private readonly array $filters,
        private readonly ?string $grantId = null,
        private readonly int $part = self::PART,
    ) {}

    public static function ofList(HasTable $list): self
    {
        $query = $list->getFilteredSortedTableQuery();
        assert($query instanceof Builder);
        /** @var Builder<TreasuryEntryModel> $query */
        $filters = [];

        foreach ($list->getTable()->getFilterIndicators() as $indicator) {
            $label = $indicator->getLabel();
            $filters[] = $label instanceof Htmlable ? html_entity_decode(strip_tags($label->toHtml()), ENT_QUOTES | ENT_HTML5) : $label;
        }

        $grantId = $list->getTableFilterState('grant')['value'] ?? null;

        return new self($query, $filters, is_string($grantId) && $grantId !== '' ? $grantId : null);
    }

    public static function fileName(): string
    {
        return Str::slug(self::text('file')).'-'.app(TimezoneServiceInterface::class)->today()->format('Y-m-d');
    }

    public static function title(): string
    {
        return Str::ucfirst(self::text('file')).' '.app(TimezoneServiceInterface::class)->today()->format('d/m/Y');
    }

    /**
     * The entries first: the other sheet says what they added up to
     *
     * @return array{ExportSheet, ExportSheet}
     */
    public function sheets(): array
    {
        $columns = ['occurred_on', 'year', 'kind', 'concept', 'counterparty', 'category', 'activity', 'grants', 'account', 'to_account', 'amount', 'transfer', 'documents', 'origin'];

        return [
            new ExportSheet(self::text('sheets.entries'), array_map(static fn (string $column): string => self::text('columns.'.$column), $columns), $this->rows()),
            new ExportSheet(self::text('sheets.summary'), [], $this->summary()),
        ];
    }

    /**
     * Which entries they are is asked once: one written or deleted meanwhile neither moves the parts
     * nor leaves another out
     *
     * @return iterable<list<string|Money|DateTimeInterface|null>>
     */
    public function rows(): iterable
    {
        /** @var list<string> $ids */
        $ids = $this->query->clone()->pluck('treasury_entries.id')->all();

        foreach (array_chunk($ids, $this->part) as $part) {
            $this->collected($part);
            $entries = TreasuryEntryModel::query()
                ->with(['fiscalYear', 'account', 'toAccount', 'category', 'activity', 'grantShares.grant', 'vouchers', 'payment.source', 'statementMatches'])
                ->findMany($part)
                ->keyBy('id');

            foreach ($part as $id) {
                $entry = $entries->get($id);

                if ($entry instanceof TreasuryEntryModel) {
                    yield $this->row($entry);
                }
            }
        }
    }

    /**
     * What of them settles what the opening had to be collected of the grant is of it whole
     *
     * @param  list<string>  $ids
     */
    private function collected(array $ids): void
    {
        if ($this->grantId !== null) {
            $kind = GrantShareKind::Received->value;
            $this->shared[$kind] = ($this->shared[$kind] ?? 0) + (int) TreasuryEntryModel::collectedOfGrants()->where('pendings.grant_id', $this->grantId)->whereIn('entries.id', $ids)->sum('entries.effect_cents');
        }
    }

    /**
     * A transfer only moves money, so it goes in a column of its own: the amounts add up to what the
     * treasury won or lost
     *
     * @return list<string|Money|DateTimeInterface|null>
     */
    private function row(TreasuryEntryModel $entry): array
    {
        $isTransfer = $entry->kind === EntryKind::Transfer->value;
        [$from, $to] = [$entry->account->name, $entry->toAccount?->name];
        // The other way round when it is reversed
        [$from, $to] = $isTransfer && $entry->effect_cents > 0 ? [(string) $to, $from] : [$from, $to];
        $this->entries++;
        $this->sums[$entry->kind] = ($this->sums[$entry->kind] ?? 0) + $entry->effect_cents;

        foreach ($entry->grantShares->where('grant_id', $this->grantId) as $share) {
            $this->shared[$share->kind] = ($this->shared[$share->kind] ?? 0) + $share->counted_cents;
        }

        return [
            $entry->occurred_on,
            $entry->fiscalYear->label,
            $this->kindOf($entry),
            $entry->concept,
            $entry->counterparty,
            $entry->category?->name,
            $entry->activity?->name,
            $this->together(GrantShareFields::told($entry)),
            $from,
            $to,
            $isTransfer ? null : Money::fromCents($entry->effect_cents),
            $isTransfer ? Money::fromCents($entry->amount_cents) : null,
            $this->together($entry->vouchers->map(static fn (TreasuryVoucherModel $voucher): ?string => $voucher->document_number)->all()),
            $this->originOf($entry),
        ];
    }

    private function kindOf(TreasuryEntryModel $entry): string
    {
        $kind = TreasuryTexts::text('entries.'.($entry->movement === null ? 'kinds.'.$entry->kind : 'movements.'.$entry->movement));

        return $entry->reverses_entry_id === null ? $kind : self::text('reversal', ['kind' => $kind]);
    }

    /**
     * How it came to the ledger
     */
    private function originOf(TreasuryEntryModel $entry): string
    {
        return match (true) {
            $entry->payment_id !== null => $entry->payment->source->label ?? self::text('origins.automatic'),
            $entry->statementMatches->contains(static fn (TreasuryStatementMatchModel $match): bool => $match->is_entered) => self::text('origins.statement'),
            default => self::text('origins.by_hand'),
        };
    }

    /**
     * On one line: a line break inside a field of a CSV is more than some programs can read
     *
     * @param  array<string|null>  $texts
     */
    private function together(array $texts): ?string
    {
        $texts = array_filter($texts, filled(...));

        return $texts === [] ? null : implode(' | ', $texts);
    }

    /**
     * @return iterable<list<string|int|Money|DateTimeInterface>>
     */
    private function summary(): iterable
    {
        $sum = fn (EntryKind $kind): Money => Money::fromCents($this->sums[$kind->value] ?? 0);
        [$income, $expenses, $equity] = [$sum(EntryKind::Income), Money::zero()->minus($sum(EntryKind::Expense)), $sum(EntryKind::Equity)];

        yield [TreasuryTexts::text('exports.site'), app(SiteBrandingServiceInterface::class)->siteName()];
        yield [TreasuryTexts::text('exports.on'), app(TimezoneServiceInterface::class)->today()];
        yield [self::text('summary.filters'), $this->filters === [] ? self::text('summary.all') : implode("\n", $this->filters)];
        yield [self::text('summary.entries'), $this->entries];
        yield [self::text('summary.income'), $income];
        yield [self::text('summary.expenses'), $expenses];
        yield [self::text('summary.difference'), $income->minus($expenses)];
        yield [self::text('summary.equity'), $equity];

        if ($this->grantId !== null) {
            foreach (GrantShareKind::cases() as $kind) {
                yield [self::text('summary.of_the_grant.'.$kind->value), Money::fromCents($this->shared[$kind->value] ?? 0)];
            }
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('exports.ledger.'.$key, $replace);
    }
}
