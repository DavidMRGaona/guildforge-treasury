<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Modules\Treasury\Application\DTOs\GrantExpenseDTO;
use Modules\Treasury\Application\DTOs\GrantNoticeDTO;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * What is told about a grant on its page, each notice with the entries it is about
 */
final class GrantNotices
{
    /** Entries told with each notice; how many more there are is said */
    private const int SHOWN = 5;

    public static function section(): Section
    {
        /** @var view-string $view */
        $view = 'treasury::filament.grant-notices';

        return Section::make(self::text('title'))
            ->description(self::text('description'))
            ->icon('heroicon-o-exclamation-triangle')
            ->iconColor('warning')
            ->visible(static fn (TreasuryGrantModel $record): bool => self::of($record) !== [])
            ->schema([View::make($view)->viewData(static fn (TreasuryGrantModel $record): array => ['notices' => self::of($record)])]);
    }

    /**
     * @return list<array{title: string, text: string, entries: list<array{url: string, text: string}>, more: string|null}>
     */
    private static function of(TreasuryGrantModel $record): array
    {
        $today = new DateTimeImmutable(app(TimezoneServiceInterface::class)->today()->format('Y-m-d'));

        return array_map(static function (GrantNoticeDTO $notice) use ($record): array {
            $money = static fn (?Money $amount): string => $amount instanceof Money ? TreasuryTexts::money($amount) : '';
            $more = count($notice->expenses) - self::SHOWN;

            return [
                'title' => self::text('kinds.'.$notice->kind->value.'.title'),
                'text' => self::text('kinds.'.$notice->kind->value.'.text', [
                    'day' => $record->justify_by?->format('d/m/Y') ?? '',
                    'amount' => $money($notice->amount),
                    'limit' => $money($notice->limit),
                ]),
                'entries' => array_map(static fn (GrantExpenseDTO $expense): array => [
                    'url' => TreasuryEntryResource::getUrl('view', ['record' => $expense->entryId]),
                    'text' => self::text('entry', ['concept' => $expense->concept, 'day' => $expense->paidOn->format('d/m/Y'), 'amount' => $money($notice->kind === GrantNotice::BigPrize ? $expense->amount : $expense->shared)]),
                ], array_slice($notice->expenses, 0, self::SHOWN)),
                'more' => $more > 0 ? trans_choice('treasury::messages.grants.notices.more', $more, ['count' => $more]) : null,
            ];
        }, app(GrantAccountInterface::class)->of($record->id)->notices($today));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.notices.'.$key, $replace);
    }
}
