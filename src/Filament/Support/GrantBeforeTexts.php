<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * How what there was of a grant before the first fiscal year reads, wherever it is told
 */
final class GrantBeforeTexts
{
    /**
     * @param  string  $key  under `grants.before`, with the day the first year started as `:day`
     */
    public static function text(string $key, ?Money $amount = null): string
    {
        return TreasuryTexts::text('grants.before.'.$key, ['day' => self::day(), 'amount' => $amount instanceof Money ? TreasuryTexts::money($amount) : '']);
    }

    /**
     * «Segundo pago de 2025 · 300,00 €»
     */
    public static function pending(TreasuryPendingModel $pending): string
    {
        return $pending->concept.' · '.TreasuryTexts::money(Money::fromCents($pending->amount_cents));
    }

    private static function day(): string
    {
        $first = app(FiscalYearRepositoryInterface::class)->first();

        return $first instanceof FiscalYear ? $first->startsOn->format('d/m/Y') : TreasuryTexts::text('grants.before.first_year');
    }
}
