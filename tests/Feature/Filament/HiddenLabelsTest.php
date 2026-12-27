<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\EditOpening;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * A hidden label is still read by a screen reader: without one of its own, Filament makes it up from
 * the name in the code, which is English
 */
final class HiddenLabelsTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_none_is_left_to_be_made_up(): void
    {
        $madeUp = [];
        $hidden = 0;

        foreach (File::allFiles(dirname(__DIR__, 3).'/src/Filament') as $file) {
            // From where each component is made to where its label is hidden
            preg_match_all('/::make\((?:(?!::make\().)*?->hiddenLabel\(\)/s', $file->getContents(), $found);

            foreach ($found[0] as $component) {
                $hidden++;

                if (! str_contains($component, '->label(')) {
                    $madeUp[] = $file->getRelativePathname().': '.strtok($component, "\n");
                }
            }
        }

        $this->assertGreaterThan(10, $hidden);
        $this->assertSame([], $madeUp);
    }

    public function test_the_ones_of_the_pages_are_in_the_language_of_the_site(): void
    {
        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryEntryResource::class, TreasuryAccountResource::class, TreasuryBudgetResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class, TreasuryActivityResource::class]);
        $this->travelTo('2027-02-01 10:00:00');
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $year = $this->firstYear();

        $this->assertLabels(['Versión del presupuesto', 'Actividades', 'Subvenciones', 'Memoria'], Livewire::test(ViewClosing::class, ['record' => $year->id])->html());
        $this->assertLabels(['Orígenes'], Livewire::test(ManagePayments::class)->html());
        InMemoryPaymentSource::install($this->app);
        $this->assertLabels(['Estado'], Livewire::test(ManagePayments::class)->html());
        $opening = Livewire::test(EditOpening::class, ['record' => $year->id])->assertOk()->instance();
        $this->assertSame(['Préstamos, fianzas y fondos de terceros', 'Pendientes de cobro y de pago'], array_map(
            static fn (string $name): string => (string) array_find($opening->getSchema('form')?->getFlatComponents(withHidden: true) ?? [], static fn (Component $component): bool => method_exists($component, 'getName') && $component->getName() === $name)?->getLabel(),
            ['equity', 'pendings'],
        ));
    }

    /**
     * @param  list<string>  $labels
     */
    private function assertLabels(array $labels, string $html): void
    {
        preg_match_all('/<dt[^>]*class="[^"]*fi-hidden[^"]*"[^>]*>(.*?)<\/dt>|<[a-z]+[^>]*fi-sr-only[^>]*>(.*?)<\//s', $html, $found);
        $said = array_map(static fn (string $one, string $other): string => trim(strip_tags($one.$other)), $found[1], $found[2]);

        foreach ($labels as $label) {
            $this->assertContains($label, $said);
        }
    }
}
