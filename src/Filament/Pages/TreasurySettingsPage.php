<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Pages;

use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\SafeModuleNavigation;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\Enums\SettingsRefusal;
use Modules\Treasury\Domain\Exceptions\SettingsRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Support\TreasuryTexts;

/**
 * «Configuración → Tesorería», with `treasury.manage`: the month fiscal years start in, fixed once
 * there is one, and the account each payment that comes from another module goes to
 *
 * @property Schema $form
 */
final class TreasurySettingsPage extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;
    use SafeModuleNavigation;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 190;

    protected static ?string $slug = 'tesoreria';

    protected string $view = 'filament.pages.simple-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The settings the form was filled with: the service refuses to save over others
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $read = [];

    public static function getNavigationLabel(): string
    {
        return self::text('navigation');
    }

    public function getTitle(): string
    {
        return self::text('title');
    }

    public static function canAccess(): bool
    {
        return self::userCan(TreasuryPermissions::MANAGE);
    }

    public function mount(TreasurySettingsInterface $settings): void
    {
        $this->load($settings->current());
    }

    public function form(Schema $schema): Schema
    {
        $fixed = static fn (): bool => ! app(TreasurySettingsInterface::class)->canChangeStartMonth();

        return $schema
            ->statePath('data')
            ->components([
                Section::make(self::text('sections.year'))
                    ->schema([
                        Select::make('fiscal_year_start_month')
                            ->label(self::text('fields.fiscal_year_start_month'))
                            ->helperText(static fn (): string => self::text($fixed() ? 'helpers.fiscal_year_start_month_fixed' : 'helpers.fiscal_year_start_month'))
                            ->options($this->months())
                            ->selectablePlaceholder(false)
                            ->disabled($fixed)
                            // Even so: a month chosen just before somebody opened a year is refused, not ignored
                            ->dehydrated()
                            ->required(),
                    ]),

                Section::make(self::text('sections.payments'))
                    ->description(self::text('sections.payments_description'))
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        ...array_map(
                            static fn (PaymentMethod $method): Select => self::account('payment_accounts.'.$method->value, $method->value),
                            PaymentMethod::cases(),
                        ),
                        self::account('unclassified_account', 'unclassified_account')
                            ->helperText(self::text('helpers.unclassified_account')),
                    ]),
            ]);
    }

    public function save(TreasurySettingsInterface $settings): void
    {
        // Livewire methods can be called without the page's button
        abort_unless(self::canAccess(), 403);

        $read = TreasurySettings::fromStored($this->read);

        try {
            $settings->save(TreasurySettings::fromStored([...$this->read, ...$this->form->getState()]), $read);
        } catch (SettingsRefusedException $refused) {
            $message = self::text('refusals.'.$refused->reason->value);
            $field = match ($refused->reason) {
                SettingsRefusal::StartMonthFixed => 'data.fiscal_year_start_month',
                SettingsRefusal::UnclassifiedAccountShared => 'data.unclassified_account',
                SettingsRefusal::AccountUnavailable, SettingsRefusal::ChangedMeanwhile => null,
            };

            if ($refused->reason === SettingsRefusal::StartMonthFixed) {
                // The field cannot be changed any more: back to the month in force, so the rest can be saved
                $this->data['fiscal_year_start_month'] = $read->startMonth->value;
            }

            if ($field !== null) {
                throw ValidationException::withMessages([$field => $message]);
            }

            Notification::make()->danger()->title($message)->persistent()->send();

            return;
        }

        $this->load($settings->current());
        Notification::make()->success()->title(self::text('saved'))->send();
    }

    private function load(TreasurySettings $settings): void
    {
        $this->read = $settings->toStored();
        $this->form->fill($this->read);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label((string) __('common.save'))
                ->submit('save'),
        ];
    }

    private static function account(string $name, string $label): Select
    {
        return Select::make($name)
            ->label(self::text('fields.'.$label))
            ->placeholder(self::text('placeholder'))
            ->options(static function (): array {
                $options = [];

                foreach (app(AccountRepositoryInterface::class)->all() as $account) {
                    if ($account->isActive) {
                        $options[$account->id] = $account->name->value;
                    }
                }

                return $options;
            });
    }

    /**
     * @return array<int, string>
     */
    private function months(): array
    {
        $months = [];

        foreach (range(1, 12) as $month) {
            $months[$month] = TreasuryTexts::text('months.'.$month);
        }

        return $months;
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('settings.'.$key);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]);
    }
}
