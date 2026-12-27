<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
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
            ->modalHeading(static fn (array $arguments): string => self::closingText(MoneyLeftOver::fromArray($arguments)->isThere() ? 'heading' : 'heading_to_come'))
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalIconColor('warning')
            ->schema(static fn (array $arguments): array => self::whatIsLeft(MoneyLeftOver::fromArray($arguments)))
            ->modalSubmitActionLabel(self::closingText('submit'))
            ->action(function (Action $action, array $arguments): void {
                $this->acceptedLeft = MoneyLeftOver::fromArray($arguments);
                $this->isAskedAgain = false;
                $this->saveClosing();

                if ($this->isAskedAgain) {
                    $action->halt();
                }
            });
    }

    private function askAboutMoneyLeft(MoneyLeftOver $left): void
    {
        if ($this->mountedActions === []) {
            $this->mountAction('closeWithMoneyLeft', $left->toArray());

            return;
        }

        // It was another amount when it was asked: nothing is taken for the new one
        $this->isAskedAgain = true;
        $this->replaceMountedAction('closeWithMoneyLeft', $left->toArray());
    }

    /**
     * What came in may be claimed; what is still to come is told apart, since nobody has it
     *
     * @return list<Component>
     */
    private static function whatIsLeft(MoneyLeftOver $left): array
    {
        $counts = $left->countsToCome->isPositive() ? ' '.self::closingText('to_come_counts', ['amount' => TreasuryTexts::money($left->countsToCome)]) : '';

        return [
            self::told('counts', $left->counts),
            self::told('of_the_opening', $left->ofTheOpening),
            Callout::make(self::closingText('claim'))
                ->description(self::closingText('claim_text'))
                ->warning()
                ->visible($left->isThere()),
            self::told('to_come', $left->toCome, $counts),
            Checkbox::make('confirmation')
                ->label(self::closingText($left->isThere() ? 'confirmation' : 'confirmation_to_come'))
                ->accepted()
                ->required(),
        ];
    }

    private static function told(string $part, Money $amount, string $more = ''): Callout
    {
        return Callout::make(self::closingText($part, ['amount' => TreasuryTexts::money($amount)]))
            ->description(self::closingText($part.'_text').$more)
            ->info()
            ->visible($amount->isPositive());
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function closingText(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.closing.'.$key, $replace);
    }
}
