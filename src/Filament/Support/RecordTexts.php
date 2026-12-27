<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * Until when the suppliers, the notes and the vouchers are kept, and what is said once they went
 */
final class RecordTexts
{
    /**
     * Of a year whose accounts are approved: what went already, whatever the period says today, and until
     * when the rest is kept. What cannot be read is said, never taken for no end
     */
    public static function ofYear(string $fiscalYearId): string
    {
        $gone = TreasuryEntryModel::query()->where('fiscal_year_id', $fiscalYearId)->whereNotNull('forgotten_vouchers');
        $left = TreasuryEntryModel::query()->where('fiscal_year_id', $fiscalYearId)->whereNull('forgotten_at')
            ->where(static fn (Builder $kept): Builder => $kept->whereNotNull('counterparty')->orWhereNotNull('notes')->orWhereHas('vouchers'))
            ->count();
        $last = (clone $gone)->latest('forgotten_at')->first(['id', 'forgotten_at'])?->forgotten_at;

        return match (true) {
            $last === null => self::kept($fiscalYearId, $left, ''),
            $left === 0 => self::text('gone', ['day' => self::day($last)]),
            default => self::counted('some', $gone->count()).' '.self::kept($fiscalYearId, $left, 'rest.'),
        };
    }

    /**
     * Until when those that have them keep them
     *
     * @param  string  $of  the texts of the rest, when some went already
     */
    private static function kept(string $fiscalYearId, int $left, string $of): string
    {
        $ends = app(RecordRetentionInterface::class)->endsOn($fiscalYearId);

        return match (true) {
            ! $ends instanceof DateTimeImmutable => self::text($of.(self::isOff() ? 'none' : 'unreadable')),
            $ends > now() => self::text($of.'until', ['day' => self::day($ends)]),
            default => self::counted($of.'over', $left, ['day' => self::day($ends)]),
        };
    }

    /**
     * Of an entry; null while it has them
     */
    public static function forgotten(TreasuryEntryModel $entry): ?string
    {
        return match (true) {
            $entry->forgotten_at === null => null,
            $entry->forgotten_vouchers === null => TreasuryTexts::text('entries.forgotten.nothing', ['day' => self::day($entry->forgotten_at)]),
            default => trans_choice('treasury::messages.entries.forgotten.title', $entry->forgotten_vouchers, ['day' => self::day($entry->forgotten_at), 'count' => $entry->forgotten_vouchers]),
        };
    }

    private static function day(DateTimeInterface $at): string
    {
        return app(TimezoneServiceInterface::class)->format($at, 'd/m/Y');
    }

    private static function isOff(): bool
    {
        try {
            return app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::AccountingRecords) === null;
        } catch (RetentionPolicyUnavailableException) {
            return false;
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('closing.records.'.$key, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function counted(string $key, int $count, array $replace = []): string
    {
        return trans_choice('treasury::messages.closing.records.'.$key, $count, ['count' => $count, ...$replace]);
    }
}
