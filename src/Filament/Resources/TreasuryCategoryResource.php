<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\CategoryNotFoundException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\CreateTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\EditTreasuryCategory;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\ListTreasuryCategories;
use Modules\Treasury\Filament\Support\ConfirmedDeletion;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

/**
 * «Catálogos → Partidas de tesorería»: seen with any treasury permission, written with
 * `treasury.manage` (TreasuryCategoryPolicy), always through CategoryServiceInterface
 */
final class TreasuryCategoryResource extends BaseResource
{
    protected static ?string $model = TreasuryCategoryModel::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 65;

    protected static ?string $slug = 'partidas-de-tesoreria';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Catalogues->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return self::text('navigation');
    }

    public static function getModelLabel(): string
    {
        return self::text('model.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return self::text('model.plural');
    }

    public static function form(Schema $schema): Schema
    {
        $is = static fn (CategoryType $type): Closure => static fn (Get $get): bool => $get('type') === $type->value;

        return $schema->components([
            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')
                        ->label(self::text('fields.name'))
                        // The opening's history tells how a loan, a deposit or a fund is renamed
                        ->helperText(static fn (Get $get): ?string => $get('type') === CategoryType::Equity->value ? self::text('helpers.equity_name') : null)
                        ->required()
                        ->maxLength(CatalogueName::MAX_LENGTH)
                        // `required` lets Unicode spaces through
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || CatalogueName::normalise($value) === '') {
                                $fail(TreasuryTexts::text('validation.blank'));
                            }
                        }),

                    // Shown and still sent when it is fixed: the service refuses any other
                    Select::make('type')
                        ->label(self::text('fields.type'))
                        ->options(TreasuryTexts::options('categories.types', CategoryType::cases()))
                        ->default(CategoryType::Expense->value)
                        ->selectablePlaceholder(false)
                        ->disabled(static fn (?TreasuryCategoryModel $record): bool => self::typeRefusal($record) instanceof CategoryRefusal)
                        ->dehydrated()
                        ->helperText(static function (?TreasuryCategoryModel $record): ?string {
                            $refusal = self::typeRefusal($record);

                            return $refusal instanceof CategoryRefusal ? self::text('fixed.'.$refusal->value) : null;
                        })
                        ->live()
                        ->afterStateUpdated(static function (Set $set): void {
                            $set('model_line', null);
                        })
                        ->required(),

                    Select::make('model_line')
                        ->label(self::text('fields.model_line'))
                        ->helperText(self::text('helpers.model_line'))
                        ->options(static fn (Get $get): array => self::lines(CategoryType::tryFrom((string) $get('type'))))
                        ->visible(static fn (Get $get): bool => $get('type') !== CategoryType::Equity->value)
                        ->disabled(static fn (?TreasuryCategoryModel $record): bool => $record?->reserved !== null)
                        ->dehydrated()
                        ->required(),

                    Select::make('equity_kind')
                        ->label(self::text('fields.equity_kind'))
                        ->options(TreasuryTexts::options('categories.equity_kinds', EquityKind::cases()))
                        ->visible($is(CategoryType::Equity))
                        ->disabled(static fn (?TreasuryCategoryModel $record): bool => self::typeRefusal($record) instanceof CategoryRefusal)
                        ->dehydrated()
                        ->required(),

                    Toggle::make('is_prize')
                        ->label(self::text('fields.is_prize'))
                        ->helperText(self::text('helpers.is_prize'))
                        ->visible($is(CategoryType::Expense)),

                    Toggle::make('is_active')
                        ->label(self::text('fields.is_active'))
                        ->helperText(self::text('helpers.is_active'))
                        ->default(true)
                        ->visible(static fn (?TreasuryCategoryModel $record): bool => $record?->reserved === null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(self::text('fields.name'))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('type')
                    ->label(self::text('fields.type'))
                    ->badge()
                    ->color(static fn (mixed $state): string => match ($state) {
                        CategoryType::Income->value => 'success',
                        CategoryType::Expense->value => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(static fn (mixed $state): string => is_string($state) ? self::text('types.'.$state) : ''),

                TextColumn::make('line')
                    ->label(self::text('fields.model_line'))
                    ->state(self::line(...))
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),

                TextColumn::make('left')
                    ->label(self::text('fields.left'))
                    ->state(static function (TreasuryCategoryModel $record, ListTreasuryCategories $livewire): ?string {
                        $left = $livewire->leftOf($record->id);

                        return $left instanceof Money ? TreasuryTexts::money($left) : null;
                    })
                    ->placeholder('—')
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),

                IconColumn::make('is_active')
                    ->label(self::text('fields.is_active'))
                    ->boolean()
                    ->visibleFrom('sm'),

                IconColumn::make('is_prize')
                    ->label(self::text('fields.is_prize'))
                    ->boolean()
                    ->visibleFrom('xl'),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withExists(['opening', 'entries', 'budgetLines']))
            ->filters([
                SelectFilter::make('type')
                    // The dialog of a row stays open when somebody changes its type meanwhile
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.type'))
                    ->options(TreasuryTexts::options('categories.types', CategoryType::cases())),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    EditAction::make(),
                    self::deleteAction(),
                ]),
            ])
            ->defaultSort('name');
    }

    /**
     * Hidden for a reserved one and once it has been used; the service checks again
     */
    public static function deleteAction(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                app(CategoryServiceInterface::class)->delete($id);
            } catch (CategoryRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (CategoryNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            ->hidden(static fn (TreasuryCategoryModel $record): bool => ! $record->mayBeDeleted())
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(CategoryRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryCategories::route('/'),
            'create' => CreateTreasuryCategory::route('/create'),
            'edit' => EditTreasuryCategory::route('/{record}/edit'),
        ];
    }

    /**
     * «9. Otros gastos de la actividad», as in the model
     */
    public static function lineName(ModelLine $line): string
    {
        $name = self::text('lines.'.$line->value);

        return $line->number() === '' ? $name : $line->number().'. '.$name;
    }

    /**
     * @return array<string, string>
     */
    private static function lines(?CategoryType $type): array
    {
        $lines = [];

        foreach ($type instanceof CategoryType ? ModelLine::of($type) : [] as $line) {
            $lines[$line->value] = self::lineName($line);
        }

        return $lines;
    }

    /**
     * Its line, or its kind of equity
     */
    private static function line(TreasuryCategoryModel $record): ?string
    {
        $line = ModelLine::tryFrom((string) $record->model_line);
        $kind = EquityKind::tryFrom((string) $record->equity_kind);

        return match (true) {
            $line instanceof ModelLine => self::lineName($line),
            $kind instanceof EquityKind => self::text('equity_kinds.'.$kind->value),
            default => null,
        };
    }

    private static function typeRefusal(?TreasuryCategoryModel $record): ?CategoryRefusal
    {
        try {
            return $record instanceof TreasuryCategoryModel ? app(CategoryServiceInterface::class)->typeRefusal($record->id) : null;
        } catch (CategoryNotFoundException) {
            return null;
        }
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('categories.'.$key);
    }
}
