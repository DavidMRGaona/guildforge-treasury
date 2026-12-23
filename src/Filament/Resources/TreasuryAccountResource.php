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
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\CreateTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\EditTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ManageBalanceChecks;
use Modules\Treasury\Filament\Support\BalanceCheckActions;
use Modules\Treasury\Filament\Support\ConfirmedDeletion;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;

/**
 * «Catálogos → Cuentas de tesorería»: seen with any treasury permission, written with
 * `treasury.manage` (TreasuryAccountPolicy). Every write but the order goes through
 * AccountServiceInterface. The whole IBAN is only on the edit page; lists show it masked.
 */
final class TreasuryAccountResource extends BaseResource
{
    protected static ?string $model = TreasuryAccountModel::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?int $navigationSort = 60;

    protected static ?string $slug = 'cuentas-de-tesoreria';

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
        return $schema->components([
            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')
                        ->label(self::text('fields.name'))
                        ->required()
                        ->maxLength(CatalogueName::MAX_LENGTH)
                        // `required` lets Unicode spaces through
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || CatalogueName::normalise($value) === '') {
                                $fail(TreasuryTexts::text('validation.blank'));
                            }
                        }),

                    Select::make('type')
                        ->label(self::text('fields.type'))
                        ->options(TreasuryTexts::options('accounts.types', AccountType::cases()))
                        ->default(AccountType::Bank->value)
                        ->selectablePlaceholder(false)
                        ->live()
                        ->required(),

                    TextInput::make('iban')
                        ->label(self::text('fields.iban'))
                        ->helperText(self::text('helpers.iban'))
                        ->visible(static fn (Get $get): bool => $get('type') === AccountType::Bank->value)
                        ->maxLength(Iban::MAX_LENGTH + 10)
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || ! Iban::isValid($value)) {
                                $fail(self::text('validation.iban'));
                            }
                        }),

                    Toggle::make('is_active')
                        ->label(self::text('fields.is_active'))
                        ->helperText(self::text('helpers.is_active'))
                        ->default(true),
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
                    ->color('gray')
                    ->formatStateUsing(static fn (mixed $state): string => is_string($state) ? self::text('types.'.$state) : ''),

                TextColumn::make('balance')
                    ->label(self::text('fields.balance'))
                    ->state(static fn (TreasuryAccountModel $record, ListTreasuryAccounts $livewire): string => TreasuryTexts::money($livewire->balanceOf($record->id)))
                    ->alignment(Alignment::End),

                TextColumn::make('iban')
                    ->label(self::text('fields.iban'))
                    ->state(static fn (TreasuryAccountModel $record): ?string => $record->iban !== null && Iban::isValid($record->iban) ? Iban::fromString($record->iban)->masked() : null)
                    ->placeholder('—')
                    ->visibleFrom('xl'),

                IconColumn::make('is_active')
                    ->label(self::text('fields.is_active'))
                    ->boolean()
                    ->visibleFrom('sm'),

                // The last day it squared with the ledger; below, the difference found since, if any
                TextColumn::make('squared_on')
                    ->label(self::text('fields.squared_on'))
                    ->state(static fn (TreasuryAccountModel $record, ListTreasuryAccounts $livewire): string => $livewire->squaredOn($record->id))
                    ->color(static fn (TreasuryAccountModel $record, ListTreasuryAccounts $livewire): ?string => $livewire->offSince($record->id) === null ? null : 'warning')
                    ->description(static fn (TreasuryAccountModel $record, ListTreasuryAccounts $livewire): ?string => $livewire->offSince($record->id))
                    ->wrap()
                    ->visibleFrom('md'),

                TextColumn::make('updated_at')
                    ->label(TreasuryTexts::text('common.updated_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('2xl'),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->withExists(TreasuryAccountModel::HOLDERS))
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    BalanceCheckActions::check(),
                    BalanceCheckActions::list(),
                    EditAction::make(),
                    self::deleteAction(),
                ]),
            ])
            // Only the whole list: dragging a searched one would number just the rows shown
            ->reorderable('sort', static fn (ListTreasuryAccounts $livewire): bool => ! $livewire->hasTableSearch())
            ->defaultSort('sort');
    }

    /**
     * Hidden once the account has been used; the service checks again
     */
    public static function deleteAction(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                app(AccountServiceInterface::class)->delete($id);
            } catch (AccountRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (AccountNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            ->hidden(static fn (TreasuryAccountModel $record, Page $livewire): bool => $record->isHeld()
                || ($livewire instanceof ListTreasuryAccounts ? $livewire->settings() : app(TreasurySettingsInterface::class)->current())->uses($record->id))
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(AccountRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryAccounts::route('/'),
            'create' => CreateTreasuryAccount::route('/create'),
            'edit' => EditTreasuryAccount::route('/{record}/edit'),
            'checks' => ManageBalanceChecks::route('/{record}/comprobaciones'),
        ];
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('accounts.'.$key);
    }
}
