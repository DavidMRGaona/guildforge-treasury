<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Callout;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;

/**
 * Closing a grant with money left over is asked in a dialog that says how much and what becomes of it,
 * with a box to tick. The service said the amount, and checks it again when it is saved.
 */
trait ConfirmsMoneyLeft
{
    /** What whoever closes it has just taken; of this request alone, so nothing the browser keeps */
    protected ?MoneyLeftOver $acceptedLeft = null;

    /** Whether the amount was another by the time it was saved */
    private bool $isAskedAgain = false;

    /**
     * Saves the form of the page again, as its button does
     */
    abstract protected function saveClosing(): void;

    public function closeWithMoneyLeftAction(): Action
    {
        return Action::make('closeWithMoneyLeft')
            ->modalHeading(self::closingText('heading'))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->schema(static fn (array $arguments): array => [
                self::told('counts', self::moneyOf($arguments, 'counts')),
                self::told('of_the_opening', self::moneyOf($arguments, 'of_the_opening')),
                Callout::make(self::closingText('claim'))
                    ->description(self::closingText('claim_text'))
                    ->warning(),
                Checkbox::make('confirmation')
                    ->label(self::closingText('confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::closingText('submit'))
            ->action(function (Action $action, array $arguments): void {
                $this->acceptedLeft = new MoneyLeftOver(self::moneyOf($arguments, 'counts'), self::moneyOf($arguments, 'of_the_opening'));
                $this->isAskedAgain = false;
                $this->saveClosing();

                if ($this->isAskedAgain) {
                    $action->halt();
                }
            });
    }

    private function askAboutMoneyLeft(MoneyLeftOver $left): void
    {
        $arguments = ['counts' => $left->counts->cents, 'of_the_opening' => $left->ofTheOpening->cents];

        if ($this->mountedActions === []) {
            $this->mountAction('closeWithMoneyLeft', $arguments);

            return;
        }

        // It was another amount when it was asked: nothing is taken for the new one
        $this->isAskedAgain = true;
        $this->replaceMountedAction('closeWithMoneyLeft', $arguments);
    }

    private static function told(string $part, Money $amount): Callout
    {
        return Callout::make(self::closingText($part, ['amount' => TreasuryTexts::money($amount)]))
            ->description(self::closingText($part.'_text'))
            ->info()
            ->visible($amount->isPositive());
    }

    /**
     * @param  array<mixed>  $arguments
     */
    private static function moneyOf(array $arguments, string $part): Money
    {
        return Money::fromCents(is_int($arguments[$part] ?? null) ? $arguments[$part] : 0);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function closingText(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.closing.'.$key, $replace);
    }
}
