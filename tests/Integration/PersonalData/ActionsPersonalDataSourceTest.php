<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Infrastructure\PersonalData\ActionsPersonalDataSource;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class ActionsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    private ?Account $bank = null;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ActionsPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->aYear();
        $userId = (string) $subject->userId();
        $this->anEntry(concept: 'Luz de marzo', actorId: $userId);
        $check = $this->aCheck($this->bank(), 10_000, note: 'Con el tesorero anterior', actorId: $userId);
        app(BalanceCheckServiceInterface::class)->delete($check->id, null);
    }

    protected function personalDataTables(): array
    {
        return [
            'treasury_entries', 'treasury_write_offs', 'treasury_fiscal_years', 'treasury_budgets', 'treasury_balance_checks', 'treasury_annual_accounts',
            'treasury_payment_sources', 'treasury_statement_imports', 'treasury_statement_lines', 'treasury_statement_matches', 'treasury_changes',
        ];
    }

    public function test_every_column_that_says_who_did_something_is_told(): void
    {
        $user = UserModel::factory()->create();
        $columns = [];

        // Every foreign key to an account of the site, whatever the table
        foreach ($this->personalDataTables() as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] === 'users') {
                    $columns[] = $table.'.'.$key['columns'][0];
                }
            }
        }

        $told = array_map(static fn (array $kind): string => new $kind[0]()->getTable().'.'.$kind[1], array_values(ActionsPersonalDataSource::KINDS));

        $this->assertEqualsCanonicalizing($columns, $told);
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id))->isEmpty());
    }

    public function test_no_other_table_of_the_module_says_who_did_something(): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (str_starts_with($table, 'treasury_') && ! in_array($table, $this->personalDataTables(), true)) {
                $this->assertNotContains('users', array_column(Schema::getForeignKeys($table), 'foreign_table'), $table);
            }
        }
    }

    public function test_it_tells_how_many_things_of_each_kind_by_year_and_never_what_they_say(): void
    {
        $user = UserModel::factory()->create();
        $this->travelTo('2026-01-05 10:00:00');
        $year = $this->aYear();
        $this->anEntry(on: '2026-01-02', concept: 'Regalo para Luis Pérez', actorId: (string) $user->id);
        $this->anEntry(on: '2026-01-03', concept: 'Otro regalo', actorId: (string) $user->id);
        $this->closeYear($year->id, (string) $user->id);
        $this->approveYear($year->id, 'Acta de Luis Pérez', (string) $user->id);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertSame(['En 2026', 'En 2027'], array_column($export->records, 'title'));
        $this->assertSame('2', $export->records[0]->fields['Entradas apuntadas en el libro']);
        $this->assertSame('1', $export->records[1]->fields['Ejercicios cerrados']);
        $this->assertSame('1', $export->records[1]->fields['Cuentas aprobadas']);
        $this->assertCount(2, $export->data['entries_added']);
        $this->assertStringNotContainsString('Luis', json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_a_check_deleted_by_somebody_else_is_still_told_to_whoever_made_it(): void
    {
        [$maker, $deleter] = UserModel::factory()->count(2)->create()->all();
        $this->aYear();
        $check = $this->aCheck($this->bank(), 10_000, actorId: (string) $maker->id);
        $this->travelTo('2026-06-16 10:00:00');
        app(BalanceCheckServiceInterface::class)->delete($check->id, (string) $deleter->id);

        $made = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $maker->id));
        $deleted = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $deleter->id));

        $this->assertSame(['deleted_checks'], array_keys($made->data));
        $this->assertStringStartsWith('2026-06-15', $made->data['deleted_checks'][0]);
        $this->assertSame(['changes_made'], array_keys($deleted->data));
    }

    public function test_erasing_changes_nothing_in_the_accounts(): void
    {
        $user = UserModel::factory()->create();
        $year = $this->aYear();
        $this->anEntry(actorId: (string) $user->id);
        $this->closeYear($year->id, (string) $user->id);
        $this->approveYear($year->id, actorId: (string) $user->id);
        $before = $this->everything();

        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id)));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $this->assertSame($before, $this->everything());
    }

    public function test_whoever_did_nothing_has_nothing_to_erase(): void
    {
        $subject = PersonalDataSubject::forAccount(Str::uuid7()->toString());

        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->personalDataSource()->eraseFor($subject)->outcome);
    }

    /**
     * @return array<string, string>
     */
    private function everything(): array
    {
        $tables = [];

        foreach ($this->personalDataTables() as $table) {
            $tables[$table] = json_encode(DB::table($table)->get()->sortBy(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR))->values(), JSON_THROW_ON_ERROR);
        }

        return $tables;
    }

    private function aYear(): FiscalYear
    {
        return $this->bank instanceof Account ? $this->year : $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank()->id => 10_000]));
    }

    private function bank(): Account
    {
        return $this->bank ??= $this->anAccount();
    }
}
