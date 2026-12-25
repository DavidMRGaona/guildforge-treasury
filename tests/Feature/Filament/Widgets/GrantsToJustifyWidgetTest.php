<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament\Widgets;

use App\Application\Services\DashboardWidgetConfigServiceInterface;
use DateTimeImmutable;
use Filament\Tables\Columns\TextColumn;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Widgets\GrantsToJustifyWidget;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The grants whose justification is due soon, or overdue, on the dashboard
 */
final class GrantsToJustifyWidgetTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-01 10:00:00');
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function deadlines(): array
    {
        return [
            'long over' => ['2026-05-20', 'Acabó hace 12 días'],
            'over yesterday' => ['2026-05-31', 'Acabó ayer'],
            'today' => ['2026-06-01', 'Acaba hoy'],
            'tomorrow' => ['2026-06-02', 'Acaba mañana'],
            'in a month' => ['2026-07-01', 'Quedan 30 días'],
            'further' => ['2026-07-02', null],
        ];
    }

    #[DataProvider('deadlines')]
    public function test_it_tells_how_long_is_left(string $justifyBy, ?string $told): void
    {
        $grant = $this->aGrantUntil($justifyBy);

        $this->assertSame($told !== null, GrantsToJustifyWidget::canView());

        if ($told !== null) {
            Livewire::test(GrantsToJustifyWidget::class)
                ->assertSee(['Subvenciones por justificar', 'Ayuntamiento', '2026/14', (new DateTimeImmutable($justifyBy))->format('d/m/Y'), $told])
                ->assertSeeHtml(TreasuryGrantResource::getUrl('view', ['record' => $grant->id]));
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function urgencies(): array
    {
        return [
            'over' => ['2026-05-31', 'danger'],
            'today' => ['2026-06-01', 'warning'],
            'in a week' => ['2026-06-08', 'warning'],
            'further' => ['2026-06-09', 'gray'],
        ];
    }

    #[DataProvider('urgencies')]
    public function test_its_colour_tells_how_urgent_it_is(string $justifyBy, string $colour): void
    {
        $grant = TreasuryGrantModel::query()->findOrFail($this->aGrantUntil($justifyBy)->id);

        Livewire::test(GrantsToJustifyWidget::class)
            ->assertTableColumnExists('justify_by', static fn (TextColumn $column): bool => $column->getColor($column->getState()) === $colour, $grant);
    }

    public function test_the_last_one_justified_while_it_is_open_leaves_it_empty(): void
    {
        $grant = $this->aGrantUntil('2026-06-05');
        $widget = Livewire::test(GrantsToJustifyWidget::class)->assertCountTableRecords(1);

        TreasuryGrantModel::query()->whereKey($grant->id)->update(['status' => GrantStatus::Justified->value]);

        $widget->call('$refresh')->assertOk()->assertCountTableRecords(0)->assertSee('No queda ninguna por justificar');
        // And the dashboard, once loaded again, leaves it out
        $this->assertFalse(GrantsToJustifyWidget::canView());
    }

    public function test_whoever_loses_the_permission_gets_nothing_more_of_it(): void
    {
        $this->aGrantUntil('2026-06-05');
        $widget = Livewire::test(GrantsToJustifyWidget::class);

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));

        $widget->call('$refresh')->assertForbidden();
        Livewire::test(GrantsToJustifyWidget::class)->assertForbidden();
    }

    public function test_today_is_the_one_people_see(): void
    {
        $this->aGrantUntil('2026-06-01');
        // Already 2 June where people are
        $this->travelTo('2026-06-01 22:30:00 UTC');

        Livewire::test(GrantsToJustifyWidget::class)->assertSee('Acabó ayer');
    }

    public function test_only_those_granted_with_a_deadline_and_not_justified(): void
    {
        $this->aGrant();
        foreach ([GrantStatus::Requested, GrantStatus::Justified, GrantStatus::Closed, GrantStatus::Rejected] as $status) {
            $this->aGrantUntil('2026-06-05', $status);
        }

        $this->assertFalse(GrantsToJustifyWidget::canView());
    }

    public function test_the_most_urgent_first_and_as_many_as_the_dashboard_says(): void
    {
        $this->aGrantUntil('2026-06-20', reference: 'Tercera');
        $this->aGrantUntil('2026-05-20', reference: 'Primera');
        $this->aGrantUntil('2026-06-02', reference: 'Segunda');
        app(DashboardWidgetConfigServiceInterface::class)->saveConfig([GrantsToJustifyWidget::class => ['enabled' => true, 'sort' => 1, 'limit' => 2]]);

        Livewire::test(GrantsToJustifyWidget::class)->assertSeeInOrder(['Primera', 'Segunda'])->assertDontSee('Tercera');
    }

    public function test_only_whoever_sees_the_treasury_has_it(): void
    {
        $this->aGrantUntil('2026-06-05');
        $this->assertTrue(GrantsToJustifyWidget::canView());

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $this->assertFalse(GrantsToJustifyWidget::canView());
    }

    private function aGrantUntil(string $justifyBy, GrantStatus $status = GrantStatus::Granted, string $reference = '2026/14'): Grant
    {
        return app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Jornadas '.uniqid())->id, $status, ['reference' => $reference, 'justifyBy' => new DateTimeImmutable($justifyBy)]), null);
    }
}
