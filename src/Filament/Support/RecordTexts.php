<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use DateTimeImmutable;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * Until when the suppliers, the notes and the vouchers are kept, and what is said once they went
 */
final class RecordTexts
{
    /**
     * Of a year whose accounts are approved. What cannot be read is said, never taken for no end
     */
    public static function ofYear(string $fiscalYearId): string
    {
        $ends = app(RecordRetentionInterface::class)->endsOn($fiscalYearId);

        if (! $ends instanceof DateTimeImmutable) {
            return self::text(self::isOff() ? 'none' : 'unreadable');
        }

        $day = app(TimezoneServiceInterface::class)->format($ends, 'd/m/Y');

        if ($ends > now()) {
            return self::text('until', ['day' => $day]);
        }

        $left = TreasuryEntryModel::query()->where('fiscal_year_id', $fiscalYearId)->whereNull('forgotten_at')->count();

        return trans_choice('treasury::messages.closing.records.over', $left, ['day' => $day, 'count' => $left]);
    }

    /**
     * Of an entry; null while it has them
     */
    public static function forgotten(TreasuryEntryModel $entry): ?string
    {
        return $entry->forgotten_at === null ? null : trans_choice('treasury::messages.entries.forgotten.title', (int) $entry->forgotten_vouchers, [
            'day' => app(TimezoneServiceInterface::class)->format($entry->forgotten_at, 'd/m/Y'),
            'count' => (int) $entry->forgotten_vouchers,
        ]);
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
}
