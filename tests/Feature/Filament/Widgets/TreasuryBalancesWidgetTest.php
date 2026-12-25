<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament\Widgets;

use Illuminate\Database\Eloquent\Collection;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Widgets\GrantsToJustifyWidget;
use Modules\Treasury\Filament\Widgets\TreasuryBalancesWidget;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\TreasuryServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What each account holds, on the dashboard
 */
final class TreasuryBalancesWidgetTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-01 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->bank = $this->anAccount('Banco', iban: 'ES9121000418450200051332');
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
    }

    public function test_the_module_offers_both_widgets(): void
    {
        $this->assertSame([TreasuryBalancesWidget::class, GrantsToJustifyWidget::class], (new TreasuryServiceProvider($this->app))->registerFilamentWidgets());
    }

    public function test_it_tells_what_each_account_holds_and_the_whole(): void
    {
        $this->open(100_000, 5_000);
        $this->anEntry(EntryKind::Income, 25_050, '2026-03-01', $this->bank->id);
        $this->aCheck($this->bank, 125_050, '2026-05-31');

        Livewire::test(TreasuryBalancesWidget::class)
            ->assertSeeInOrder(['Saldos de tesorería', 'Banco', '1.250,50 €', 'Comprobado el 31/05/2026', 'Caja', '50,00 €', 'Sin comprobar', 'Total', '1.300,50 €'])
            ->assertSeeHtml(e(TreasuryEntryResource::urlOfAccount($this->bank->id)))
            // Whoever looks over a shoulder has no use for it
            ->assertDontSee('1332');
    }

    public function test_an_account_that_does_not_square_says_so(): void
    {
        $this->open(100_000, 5_000);
        $this->aCheck($this->cash, 4_650, '2026-05-31');

        Livewire::test(TreasuryBalancesWidget::class)->assertSee('No cuadra: -3,50 € el 31/05/2026');
    }

    /**
     * @return array<string, array{int, int|null, bool}>
     */
    public static function standings(): array
    {
        return [
            'nobody checked it' => [5_000, null, false],
            'squares' => [5_000, 5_000, false],
            'does not square' => [5_000, 4_650, true],
            'below zero' => [-5_000, -5_000, true],
        ];
    }

    #[DataProvider('standings')]
    public function test_what_has_to_be_looked_at_stands_out(int $bank, ?int $real, bool $standsOut): void
    {
        $this->open($bank, 5_000);
        if ($real !== null) {
            $this->aCheck($this->bank, $real, '2026-05-31');
        }

        $widget = Livewire::test(TreasuryBalancesWidget::class);

        $standsOut ? $widget->assertSeeHtml('fi-color-warning') : $widget->assertDontSeeHtml('fi-color-warning');
    }

    public function test_an_account_in_use_shows_with_nothing_in_it(): void
    {
        $this->open(100_000, 0);

        Livewire::test(TreasuryBalancesWidget::class)->assertSeeInOrder(['Banco', '1.000,00 €', 'Caja', '0,00 €', 'Sin comprobar', 'Total', '1.000,00 €']);
    }

    public function test_an_overdraft_takes_away_from_the_whole(): void
    {
        $this->open(-20_000, 5_000);

        Livewire::test(TreasuryBalancesWidget::class)->assertSeeInOrder(['Banco', '-200,00 €', 'Caja', '50,00 €', 'Total', '-150,00 €']);
    }

    public function test_each_card_opens_the_entries_of_its_account_of_any_year(): void
    {
        $this->open(100_000, 5_000);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->travelTo('2027-03-01 10:00:00');
        $entries = [
            $this->anEntry(EntryKind::Income, 1_000, '2026-02-01', $this->bank->id),
            $this->anEntry(EntryKind::Income, 2_000, '2027-02-01', $this->bank->id),
        ];
        $other = $this->anEntry(EntryKind::Income, 3_000, '2026-03-01', $this->cash->id);
        $this->assertNotSame($entries[0]->fiscalYearId, $entries[1]->fiscalYearId);

        $this->assertSame(1, preg_match('/<a[^>]+href="([^"]+)"[^>]*>(?:(?!<\/a>).)*Banco/s', Livewire::test(TreasuryBalancesWidget::class)->html(), $card));
        parse_str((string) parse_url(html_entity_decode($card[1]), PHP_URL_QUERY), $query);

        $rows = static fn (Entry ...$entries): Collection => TreasuryEntryModel::query()->findMany(array_map(static fn (Entry $entry): string => $entry->id, $entries));
        Livewire::withQueryParams($query)->test(ListTreasuryEntries::class)
            ->assertCanSeeTableRecords($rows(...$entries))
            ->assertCanNotSeeTableRecords($rows($other));
    }

    public function test_it_does_not_ask_again_by_itself(): void
    {
        $this->open(100_000, 5_000);

        Livewire::test(TreasuryBalancesWidget::class)->assertDontSeeHtml('wire:poll');
    }

    public function test_one_account_alone_has_no_total(): void
    {
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, null, false));
        $this->firstYear(opening: $this->opening([$this->bank->id => 100_000]));

        Livewire::test(TreasuryBalancesWidget::class)->assertSee(['Banco', '1.000,00 €'])->assertDontSee(['Caja', 'Total']);
    }

    public function test_one_switched_off_counts_while_it_holds_something(): void
    {
        $this->open(100_000, 5_000);
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, null, false));
        Livewire::test(TreasuryBalancesWidget::class)->assertSee(['Caja', '50,00 €', '1.050,00 €']);

        $this->anEntry(EntryKind::Transfer, 5_000, '2026-02-01', $this->reactivated($this->cash), $this->bank->id);
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, null, false));
        Livewire::test(TreasuryBalancesWidget::class)->assertSee(['Banco', '1.050,00 €'])->assertDontSee('Caja');
    }

    public function test_the_one_for_payments_not_classified_shows_only_with_something_in_it(): void
    {
        $this->open(100_000, 5_000);
        $pile = $this->anAccount('Por clasificar');
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $pile->id));
        Livewire::test(TreasuryBalancesWidget::class)->assertDontSee('Por clasificar');

        $this->anEntry(EntryKind::Income, 2_000, '2026-03-01', $pile->id);
        Livewire::test(TreasuryBalancesWidget::class)->assertSee(['Por clasificar', '20,00 €', 'Pendiente de clasificar', '1.070,00 €'])
            // Four cards: in a row of four, an amount of six figures does not fit in one line
            ->assertSeeHtml('repeat(3,')->assertDontSeeHtml('repeat(4,');
    }

    public function test_it_goes_on_with_every_year_approved(): void
    {
        $year = $this->open(100_000, 5_000);
        $this->approved($year);

        $this->assertTrue(TreasuryBalancesWidget::canView());
        Livewire::test(TreasuryBalancesWidget::class)->assertSee(['1.000,00 €', '50,00 €']);
    }

    public function test_only_whoever_sees_the_treasury_has_it_and_only_once_it_has_begun(): void
    {
        $this->assertFalse(TreasuryBalancesWidget::canView());

        $this->open(100_000, 5_000);
        $this->assertTrue(TreasuryBalancesWidget::canView());

        // As with the exports: the other two permissions are for doing, not for looking
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $this->assertFalse(TreasuryBalancesWidget::canView());
    }

    private function open(int $bank, int $cash): FiscalYear
    {
        return $this->firstYear(opening: $this->opening([$this->bank->id => $bank, $this->cash->id => $cash]));
    }

    private function reactivated(Account $account): string
    {
        return $this->editAccount($account->id, new AccountDataDTO($account->name->value, $account->type, null, true))->id;
    }
}
