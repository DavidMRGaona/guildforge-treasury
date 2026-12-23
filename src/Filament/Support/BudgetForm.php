<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\BudgetLine;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

/**
 * The form of a draft: a field for every category, blank for one the budget leaves out
 */
final class BudgetForm
{
    /** Where the amounts are, by category */
    public const string AMOUNTS = 'amounts';

    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        return [
            Section::make(self::text('table.totals.result'))
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    self::total('income', static fn (Get $get): Money => self::sum($get, CategoryType::Income)),
                    self::total('expense', static fn (Get $get): Money => self::sum($get, CategoryType::Expense)),
                    self::total('result', static fn (Get $get): Money => self::sum($get, CategoryType::Income)->minus(self::sum($get, CategoryType::Expense))),
                ]),
            self::section(CategoryType::Income),
            self::section(CategoryType::Expense),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function fill(Budget $draft): array
    {
        return [self::AMOUNTS => array_map(static fn (BudgetLine $line): string => MoneyInput::write($line->amount), $draft->lines)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, Money>
     *
     * @throws InvalidArgumentException when something in it is not an amount
     */
    public static function read(array $data): array
    {
        $amounts = [];

        foreach (self::written($data[self::AMOUNTS] ?? null) as $categoryId => $typed) {
            $amounts[$categoryId] = MoneyInput::read($typed) ?? throw new InvalidArgumentException('Not an amount');
        }

        return $amounts;
    }

    /**
     * The categories with something written that the form does not send any more: somebody deleted
     * them, or made them of another kind, and their field is gone with what it said
     *
     * @param  mixed  $written  the amounts as they are in the page
     * @param  array<string, mixed>  $data  what the form sends
     * @return list<string>
     */
    public static function lost(mixed $written, array $data): array
    {
        return array_map(strval(...), array_keys(array_diff_key(self::written($written), self::written($data[self::AMOUNTS] ?? null))));
    }

    private static function section(CategoryType $type): Section
    {
        return Section::make(self::text('table.totals.'.$type->value))
            ->description(self::text('helpers.amounts'))
            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
            ->schema(static fn (Get $get): array => array_map(self::field(...), self::categories($type, array_keys(self::written($get(self::AMOUNTS))))));
    }

    private static function field(TreasuryCategoryModel $category): TextInput
    {
        return MoneyInput::make(self::AMOUNTS.'.'.$category->id, maxCents: BudgetLine::MAX_CENTS, notNegative: true)
            ->label($category->is_active ? $category->name : self::text('fields.switched_off', ['name' => $category->name]))
            ->live(onBlur: true);
    }

    /**
     * Those that take entries, and whichever has something written: one switched off since is never
     * dropped without a word
     *
     * @param  list<string>  $written
     * @return list<TreasuryCategoryModel>
     */
    private static function categories(CategoryType $type, array $written): array
    {
        return array_values(TreasuryCategoryModel::query()
            ->where('type', $type->value)
            ->where(static fn ($query) => $query->where('is_active', true)->orWhereIn('id', $written))
            ->get()
            ->sortBy(BudgetTables::order(...))
            ->all());
    }

    /**
     * What is in the fields, those left blank aside
     *
     * @return array<string, mixed>
     */
    private static function written(mixed $amounts): array
    {
        $written = [];

        foreach (is_array($amounts) ? $amounts : [] as $categoryId => $typed) {
            if ($typed !== null && $typed !== '') {
                $written[(string) $categoryId] = $typed;
            }
        }

        return $written;
    }

    /**
     * @param  callable(Get): Money  $money
     */
    private static function total(string $name, callable $money): TextEntry
    {
        return TextEntry::make('total_'.$name)
            ->label(self::text('table.totals.'.$name))
            ->state(static fn (Get $get): string => TreasuryTexts::money($money($get)));
    }

    /**
     * Of what can be read already
     */
    private static function sum(Get $get, CategoryType $type): Money
    {
        $written = self::written($get(self::AMOUNTS));
        $ids = TreasuryCategoryModel::query()->where('type', $type->value)->whereKey(array_keys($written))->pluck('id')->all();

        return Money::sum(array_filter(array_map(static fn (string $id): ?Money => MoneyInput::read($written[$id]), $ids)));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('budgets.'.$key, $replace);
    }
}
