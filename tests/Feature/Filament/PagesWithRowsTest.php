<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Payments\PaymentNotice;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Contracts\HasTable;
use Filament\Widgets\Widget;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\StatementLineActions;
use Modules\Treasury\Filament\Support\StatementMatchActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * Whatever takes the last row out of a page of a list, the list goes to the last page with rows
 */
final class PagesWithRowsTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryStatementLineResource::class]);
        InMemoryPaymentSource::install($this->app);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->accounts = $this->accountsForPayments();
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, bool, bool}> the action, whether it is of several and whether the ledger has the lines already
     */
    public static function actionsOfTheLines(): iterable
    {
        yield 'matched' => [StatementMatchActions::MATCH, false, true];
        yield 'written in the ledger' => [StatementMatchActions::ENTER, false, false];
        yield 'discarded' => [StatementLineActions::DISCARD, false, false];
        yield 'several suggestions taken' => [StatementMatchActions::ACCEPT_MANY, true, true];
        yield 'several written in the ledger' => [StatementMatchActions::ENTER_MANY, true, false];
        yield 'several discarded' => [StatementLineActions::DISCARD_MANY, true, false];
    }

    #[DataProvider('actionsOfTheLines')]
    public function test_the_tray_goes_to_the_last_page_with_lines(string $name, bool $isOfSeveral, bool $isInTheLedger): void
    {
        $moves = [];

        foreach (range(1, 11) as $day) {
            $moves[] = [sprintf('2603%02d', $day), -1_000 - $day, 'RECIBO '.$day];
        }

        $this->importFile($this->accounts['bank'], $this->norma43($this->norma43Account($moves)), fileAccount: 0);
        // The newest go first, so the oldest one is alone in the second page
        $alone = TreasuryStatementLineModel::query()->orderBy('occurred_on')->firstOrFail();

        if ($isInTheLedger) {
            $this->anEntry(cents: 1_001, on: '2026-03-01', accountId: $this->accounts['bank']);
        }

        $page = $this->onTheSecondPage(ListStatementLines::class)->assertCanSeeTableRecords([$alone]);
        $data = match ($name) {
            StatementMatchActions::ENTER, StatementMatchActions::ENTER_MANY => ['category_id' => $this->usual('Suministros'), 'concept' => 'Luz'],
            StatementLineActions::DISCARD, StatementLineActions::DISCARD_MANY => ['reason' => DiscardReason::Repeated->value],
            default => [],
        };
        $isOfSeveral
            ? $page->selectTableRecords([$alone->getKey()])->callAction(TestAction::make($name)->table()->bulk(), $data)
            : $page->callAction(TestAction::make($name)->table($alone), $data);
        $page->assertHasNoFormErrors();

        $this->assertSame(10, TreasuryStatementLineModel::query()->pending()->count());
        $this->assertShows($page, 1, 10);
        $page->assertDontSee('No hay líneas');
    }

    public function test_the_ledger_goes_to_the_page_before_once_the_last_entry_of_one_is_deleted(): void
    {
        foreach (range(1, 21) as $day) {
            $this->anEntry(on: sprintf('2026-03-%02d', $day));
        }

        $page = $this->onTheSecondPage(ListTreasuryEntries::class)->call('gotoPage', 3);
        $page->callAction(TestAction::make('delete')->table(TreasuryEntryModel::query()->orderBy('occurred_on')->firstOrFail()), ['confirmation' => true])->assertHasNoFormErrors();

        $this->assertShows($page, 2, 10);
    }

    /**
     * Nobody does anything in the page: what is in it goes by itself, and it is looked at again
     */
    public function test_the_payments_go_to_a_page_with_rows_once_the_last_one_is_annulled(): void
    {
        $this->followPayments();

        foreach (range(1, 11) as $day) {
            $id = sprintf('0197b1f0-0000-7000-8000-0000000001%02d', $day);
            // Its day has not come
            $this->paid(on: sprintf('2026-07-%02d', $day), id: $id);
            $this->announce(PaymentNotice::Recorded, $id);
        }

        $page = $this->onTheSecondPage(ManagePayments::class);
        $this->assertShows($page, 2, 1);
        $this->annulAtItsSource('0197b1f0-0000-7000-8000-000000000111');

        $this->assertShows($page->call('$refresh'), 1, 10);
    }

    public function test_a_page_with_rows_stays_as_it_is_and_so_does_an_empty_list(): void
    {
        foreach (range(1, 12) as $day) {
            $this->anEntry(on: sprintf('2026-03-%02d', $day));
        }

        $page = $this->onTheSecondPage(ListTreasuryEntries::class);
        $page->callAction(TestAction::make('delete')->table(TreasuryEntryModel::query()->orderBy('occurred_on')->firstOrFail()), ['confirmation' => true]);
        $this->assertShows($page, 2, 1);

        TreasuryEntryModel::query()->delete();
        $this->assertShows($page->call('$refresh'), 1, 0);
        $page->assertSee('No hay');
    }

    public function test_a_dialog_opened_on_its_own_does_not_read_the_list_again(): void
    {
        foreach (range(1, 12) as $day) {
            $this->anEntry(on: sprintf('2026-03-%02d', $day));
        }

        $entry = TreasuryEntryModel::query()->orderBy('occurred_on')->firstOrFail();
        $page = $this->onTheSecondPage(ListTreasuryEntries::class);
        DB::enableQueryLog();

        $page->mountAction(TestAction::make('delete')->table($entry))->assertActionMounted(TestAction::make('delete')->table($entry));
        $this->assertSame(0, $this->timesTheListWasRead());

        $page->setActionData(['confirmation' => true])->callMountedAction();
        $this->assertSame(1, $this->timesTheListWasRead());
        $this->assertShows($page, 2, 1);
    }

    public function test_every_list_of_the_module_does_it(): void
    {
        $lists = [];

        foreach (File::allFiles(dirname(__DIR__, 3).'/src/Filament') as $file) {
            $class = $this->classIn($file);

            // A widget has no action that takes a row away, and is drawn anew with the dashboard
            if (class_exists($class) && is_a($class, HasTable::class, true) && ! is_a($class, Widget::class, true)) {
                $lists[$class] = in_array(KeepsToAPageWithRows::class, class_uses_recursive($class), true);
            }
        }

        $this->assertGreaterThan(10, count($lists));
        $this->assertSame([], array_keys($lists, false, true));
    }

    private function timesTheListWasRead(): int
    {
        return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'limit 10 offset 10')));
    }

    private function classIn(SplFileInfo $file): string
    {
        return 'Modules\\Treasury\\Filament\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
    }

    /**
     * @template TPage of \Livewire\Component&HasTable
     *
     * @param  class-string<TPage>  $page
     * @return Testable<TPage>
     */
    private function onTheSecondPage(string $page): Testable
    {
        return Livewire::test($page)->set('tableRecordsPerPage', 10)->call('gotoPage', 2);
    }

    /**
     * @param  Testable<covariant \Livewire\Component>  $page
     */
    private function assertShows(Testable $page, int $number, int $rows): void
    {
        $list = $page->instance();
        assert($list instanceof HasTable);
        $records = $list->getTableRecords();
        assert($records instanceof LengthAwarePaginator);

        $this->assertSame([$number, $number, $rows], [$page->get('paginators.page'), $records->currentPage(), $records->count()]);
    }
}
