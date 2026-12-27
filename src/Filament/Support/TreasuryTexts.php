<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use BackedEnum;
use DateTimeInterface;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * How the treasury reads in the panel: amounts in euros, periods, people and the names of the choices
 */
final class TreasuryTexts
{
    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return (string) __('treasury::messages.'.$key, $replace);
    }

    /**
     * "1.234,50 €"
     */
    public static function money(Money $amount): string
    {
        return self::text('common.money', [
            'amount' => $amount->format(self::text('common.decimal_separator'), self::text('common.thousands_separator')),
        ]);
    }

    /**
     * "+1.234,50 €", "-20,00 €"
     */
    public static function signedMoney(Money $amount): string
    {
        return ($amount->isPositive() ? '+' : '').self::money($amount);
    }

    /**
     * Green above zero, red below, as the ledger does
     */
    public static function moneyColour(Money $amount): string
    {
        return match (true) {
            $amount->isPositive() => 'success',
            $amount->isNegative() => 'danger',
            default => 'gray',
        };
    }

    /**
     * "2,4 MB", "180 KB"
     */
    public static function size(int $bytes): string
    {
        $megabytes = $bytes / (1024 * 1024);

        return $megabytes >= 1
            ? number_format($megabytes, 1, self::text('common.decimal_separator'), '').' MB'
            : max(1, (int) round($bytes / 1024)).' KB';
    }

    public static function period(DateTimeInterface $from, DateTimeInterface $to): string
    {
        return self::text('common.period', ['from' => $from->format('d/m/Y'), 'to' => $to->format('d/m/Y')]);
    }

    /**
     * The public name of an account, read when shown; never its own name, except for an anonymized
     * one, whose name is the one the core leaves
     */
    public static function person(?UserModel $account): string
    {
        if (! $account instanceof UserModel) {
            return self::text('common.nobody');
        }

        if ($account->anonymized_at !== null) {
            return (string) $account->name;
        }

        return PublicName::isMissing($account->display_name) ? self::text('common.nameless') : (string) $account->display_name;
    }

    /**
     * The choices of a select, by value
     *
     * @param  array<BackedEnum>  $cases
     * @return array<string, string>
     */
    public static function options(string $prefix, array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[(string) $case->value] = self::text($prefix.'.'.$case->value);
        }

        return $options;
    }
}
