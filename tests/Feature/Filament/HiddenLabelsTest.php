<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use Filament\Forms\Components\Repeater;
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
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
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
            foreach ($this->hiddenLabelsIn($file->getContents()) as $line => $hasOne) {
                $hidden++;

                if (! $hasOne) {
                    $madeUp[] = $file->getRelativePathname().':'.$line;
                }
            }
        }

        $this->assertGreaterThan(10, $hidden);
        $this->assertSame([], $madeUp);
    }

    /**
     * @return iterable<string, array{string, bool}> the component, and whether it has a label of its own
     */
    public static function components(): iterable
    {
        yield 'with one' => ["TextInput::make('a')->label('A')->required()->hiddenLabel()", true];
        yield 'with one said later' => ["TextInput::make('a')->hiddenLabel()->label('A')", true];
        yield 'without one' => ["TextInput::make('a')->hiddenLabel()", false];
        yield 'with that of what is inside' => ["Repeater::make('a')->schema([TextInput::make('b')->label('B')])->hiddenLabel()", false];
        yield 'hidden when told' => ["TextInput::make('a')->hiddenLabel(true)", false];
        yield 'hidden sometimes' => ["TextInput::make('a')->hiddenLabel(static fn (): bool => self::isShort())", false];
    }

    #[DataProvider('components')]
    public function test_it_tells_which_ones_have_one(string $component, bool $hasOne): void
    {
        $this->assertSame([1 => $hasOne], $this->hiddenLabelsIn('<?php return '.$component.';'));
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
        $this->assertInstanceOf(EditOpening::class, $opening);
        $labels = [];

        foreach ($opening->getSchema('form')?->getFlatComponents(withHidden: true) ?? [] as $component) {
            if ($component instanceof Repeater) {
                $labels[] = $component->getLabel();
            }
        }

        $this->assertSame(['Préstamos, fianzas y fondos de terceros', 'Pendientes de cobro y de pago'], $labels);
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

    /**
     * Read from the calls made on each component itself, never from those on what it has inside
     *
     * @return array<int, bool> whether each hidden label is somebody's, by its line
     */
    private function hiddenLabelsIn(string $code): array
    {
        $calls = new NodeFinder()->findInstanceOf(new ParserFactory()->createForHostVersion()->parse($code) ?? [], MethodCall::class);
        $further = array_map(static fn (MethodCall $call): int => spl_object_id($call->var), $calls);
        $found = [];

        foreach ($calls as $last) {
            // Only from the last call of each component
            if (in_array(spl_object_id($last), $further, true)) {
                continue;
            }

            $lines = [];

            for ($call = $last; $call instanceof MethodCall; $call = $call->var) {
                if ($call->name instanceof Identifier) {
                    $lines[$call->name->toString()] = $call->name->getStartLine();
                }
            }

            if (isset($lines['hiddenLabel'])) {
                $found[$lines['hiddenLabel']] = isset($lines['label']);
            }
        }

        return $found;
    }
}
