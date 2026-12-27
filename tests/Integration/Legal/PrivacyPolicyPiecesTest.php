<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Console\Commands\RemindGrantDeadlines;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Tests\Support\Privacy\FakeRetentionPolicy;

final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;
    use KeepsVoucherArchives;
    use SpendsGrants;
    use StoresVoucherFiles;

    private const string COPY_OF_VOUCHERS = 'Cuando preparamos una copia con los justificantes de una subvención para presentarla, esa copia se borra de la web a los tres días.';

    protected ?string $moduleName = 'treasury';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Kernel::class)->registerCommand($this->app->make(RemindGrantDeadlines::class));
        $this->travelTo('2026-06-15 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();
        parent::tearDown();
    }

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('treasury', $policy->ownTextModules);
        $this->assertNotContains('treasury', $policy->reserveModules);
        $this->assertNotContains('treasury', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['Contabilidad de la asociación', 'Datos de la contabilidad', 'Movimientos del banco:', 'Los socios, que reciben las cuentas', 'Quien concede una subvención', 'La contabilidad no cambia al darse de baja.', 'almacenamiento de los justificantes de la contabilidad'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    /**
     * No law gives the books a fixed number of years
     */
    public function test_no_text_promises_a_number_of_years(): void
    {
        foreach ($this->policyPiecesTexts() as $text) {
            // What the copy to present the vouchers lasts, which is no period of the books
            $text = str_replace(self::COPY_OF_VOUCHERS, '', $text);
            $this->assertDoesNotMatchRegularExpression('/(\d+|\b(un|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|quince|veinte|treinta))\s+(años?|meses|mes|semanas?|días?)\b|Código de Comercio/iu', $text);
        }
    }

    /**
     * Everything the module does on its own is here: whoever adds a task looks at what the policy says of it
     */
    public function test_the_tasks_of_the_module_are_those_the_policy_was_written_with(): void
    {
        $this->assertSame(['treasury:history', 'treasury:payments', 'treasury:records', 'treasury:remind-grants', 'treasury:statements', 'treasury:voucher-archives'], array_keys($this->tasks()));
    }

    /**
     * «Los importes, las fechas, los conceptos y las cuentas aprobadas no se borran con el paso del tiempo»,
     * and the rest goes with the period of the label (treasury#39)
     */
    public function test_the_names_and_the_vouchers_go_when_the_policy_says_and_no_time_deletes_the_rest(): void
    {
        $line = $this->line('Contabilidad');
        $this->assertStringContainsString('Los importes, las fechas, los conceptos y las cuentas aprobadas no se borran con el paso del tiempo.', $line);
        $this->assertStringContainsString('El nombre de quien paga o cobra, las notas y los justificantes se conservan '.RetentionLabel::AccountingRecords->token().'.', $line);
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords));
        $year = $this->firstYear();
        $this->anEntry(vouchers: [new Voucher(null, 'https://example.org/factura.pdf', 'F-1', new DateTimeImmutable('2026-03-01'), 'B12345674')]);
        $this->approved($year);
        $kept = fn (): array => array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), ['treasury_entries', 'treasury_vouchers', 'treasury_annual_accounts']);
        $before = $kept();
        $this->assertSame([1, 1, 1], array_map(count(...), $before));

        $this->travelTo('2086-06-15 10:00:00');
        $this->aNightGoesBy();
        $this->assertEquals($before, $kept(), 'It is the period of the label that deletes');

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->aNightGoesBy();
        [$entries, $vouchers, $accounts] = $kept();
        $goes = array_flip(['counterparty', 'notes', 'forgotten_at', 'forgotten_vouchers']);
        $this->assertEquals([array_diff_key((array) $before[0][0], $goes), [], $before[2]], [array_diff_key((array) $entries[0], $goes), $vouchers, $accounts]);
    }

    /**
     * «esa copia se borra de la web a los tres días»
     */
    public function test_the_copy_of_the_vouchers_of_a_grant_goes_when_the_policy_says(): void
    {
        $this->assertStringContainsString(self::COPY_OF_VOUCHERS, $this->line('Contabilidad'));
        $this->firstYear();
        $grant = $this->aGrant();
        $this->spent($grant, 1_000, vouchers: [$this->withFile()]);
        app(VoucherArchivesInterface::class)->request($grant->id, null);

        $this->travelTo('2026-06-18 09:00:00');
        $this->aNightGoesBy();
        $this->assertCount(1, $this->archiveFiles());

        $this->travelTo('2026-06-18 11:00:00');
        $this->aNightGoesBy();
        $this->assertSame([], $this->archiveFiles());
    }

    /**
     * «cuando la asamblea aprueba las cuentas de ese ejercicio, o las del siguiente si el movimiento quedó sin resolver»
     */
    public function test_the_text_of_the_bank_goes_when_the_policy_says(): void
    {
        $this->assertStringContainsString('se borra cuando la asamblea aprueba las cuentas de ese ejercicio, o las del siguiente si el movimiento quedó sin resolver.', $this->line('Movimientos del banco'));
        $year = $this->firstYear();
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        [$dealtWith, $left] = $this->bankSays('RECIBO DE ANA PEREZ', 'TRANSFERENCIA A LUIS GIL');
        app(StatementMatchServiceInterface::class)->enter($dealtWith, new StatementEntryDTO(EntryKind::Expense, 'Luz', $this->usual('Suministros')), null);
        $texts = static fn (): array => TreasuryStatementLineModel::query()->orderBy('position')->pluck('text')->all();
        $prints = TreasuryStatementLineModel::query()->orderBy('position')->pluck('text_key')->all();

        $this->closed($year);
        $this->aNightGoesBy();
        $this->assertSame(['RECIBO DE ANA PEREZ', 'TRANSFERENCIA A LUIS GIL'], $texts());

        $this->approveYear($year->id);
        $this->aNightGoesBy();
        $this->assertSame([null, 'TRANSFERENCIA A LUIS GIL'], $texts());

        $this->approved($next);
        $this->aNightGoesBy();
        $this->assertSame([null, null], $texts());

        // «Queda una huella que no permite recuperar el texto»: made with the key of the application
        $this->assertSame($prints, TreasuryStatementLineModel::query()->orderBy('position')->pluck('text_key')->all());
        $this->assertNotContains(hash('sha256', 'RECIBO DE ANA PEREZ'), $prints);
        $this->assertStringContainsString('Queda una huella', $this->line('Movimientos del banco'));
    }

    /**
     * «Tapamos los números de cuenta y de tarjeta que reconocemos»
     */
    public function test_the_numbers_of_accounts_and_cards_are_masked_as_the_policy_says(): void
    {
        $this->assertStringContainsString('Tapamos los números de cuenta y de tarjeta que reconocemos.', $this->policyPieces()->uses[0]->data);
        $this->firstYear();
        $this->bankSays('ANA '.self::OTHER_IBAN, 'TARJETA 4111111111111111');

        $kept = implode(' ', TreasuryStatementLineModel::query()->pluck('text')->all());
        $this->assertStringContainsString('ANA', $kept);
        $this->assertStringNotContainsString(self::OTHER_IBAN, $kept);
        $this->assertStringNotContainsString('4111111111111111', $kept);
    }

    /**
     * «no guardamos en ella quién pagó», in any table of the module
     */
    public function test_who_paid_is_kept_nowhere_as_the_policy_says(): void
    {
        $this->assertStringContainsString('no guardamos en ella quién pagó.', $this->policyPieces()->uses[0]->data);
        InMemoryPaymentSource::install($this->app);
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->paid(payer: 'Ana Pérez');
        $this->followPayments();
        $this->assertCount(1, $this->entered());
        $tables = array_filter(Schema::getTableListing(schemaQualified: false), static fn (string $table): bool => str_starts_with($table, 'treasury_'));
        $this->assertGreaterThan(15, count($tables));

        foreach ($tables as $table) {
            $this->assertStringNotContainsString('Ana Pérez', json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $table);
        }
    }

    /**
     * The history goes with the period of the internal records, which each site chooses, and never what
     * comes after the last approval, nor before there is one
     */
    public function test_the_history_goes_when_the_policy_says(): void
    {
        $this->assertStringContainsString(RetentionLabel::InternalLogs->token().'. Aunque pase ese plazo, no se borra nada posterior a la última aprobación de las cuentas, ni antes de que se aprueben las primeras.', $this->line('Historial de la contabilidad'));
        $oneYear = static fn (): FakeRetentionPolicy => FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::InternalLogs, 1);
        $this->app->instance(RetentionPolicyInterface::class, $oneYear());
        $year = $this->firstYear();
        $this->anEntry();
        $changes = static fn (): int => TreasuryChangeModel::query()->count();
        $written = $changes();
        $this->assertGreaterThan(0, $written);

        $this->travelTo('2036-06-15 10:00:00');
        $this->aNightGoesBy();
        $this->assertSame($written, $changes(), 'Nothing before the first approval');

        $this->approved($year);
        $this->anEntryOfTheHistory('2036-06-15 09:00:00', 'before');
        $this->anEntryOfTheHistory('2036-06-15 11:00:00', 'after');
        $this->travelTo('2046-06-15 10:00:00');
        $this->app->instance(RetentionPolicyInterface::class, $oneYear()->disabled(RetentionPeriodKey::InternalLogs));
        $all = $changes();
        $this->aNightGoesBy();
        $this->assertSame($all, $changes(), 'It is the period of the label that deletes');

        $this->app->instance(RetentionPolicyInterface::class, $oneYear());
        $this->aNightGoesBy();
        $this->assertDatabaseMissing('treasury_changes', ['subject_id' => $this->subject('before')]);
        $this->assertDatabaseHas('treasury_changes', ['subject_id' => $this->subject('after')]);
    }

    /**
     * The dialog to leave does not say it, so the policy is where people learn that the books may name them
     * and that they have to ask.
     */
    public function test_whoever_leaves_is_told_that_the_books_may_name_them_and_whom_to_ask(): void
    {
        $leaving = implode(' ', array_map(static fn ($line): string => $line->text, $this->policyPieces()->leaving));

        $this->assertStringContainsString('Puede seguir llevando su nombre', $leaving);
        $this->assertStringContainsString('escriba a la asociación', $leaving);
    }

    /**
     * The files of the vouchers are kept by a provider, which the core only names for the images.
     */
    public function test_the_provider_that_keeps_the_vouchers_is_named(): void
    {
        $said = [];

        foreach ($this->policyPieces()->listItems as $item) {
            $said[$item->slot->value][] = $item->text;
        }

        $this->assertSame(['almacenamiento de los justificantes de la contabilidad'], $said[PolicyListSlot::Processors->value] ?? []);
        $this->assertSame(['almacenamiento de los justificantes de la contabilidad'], $said[PolicyListSlot::OutsideEeaProviders->value] ?? []);
    }

    /**
     * The line of the periods with that label
     */
    private function line(string $label): string
    {
        return array_find(
            array_map(static fn ($line): string => $line->text, $this->policyPieces()->retention),
            static fn (string $text): bool => str_starts_with($text, '<strong>'.$label.':</strong>'),
        ) ?? $this->fail('No line says how long «'.$label.'» is kept.');
    }

    /**
     * What the module has the scheduler do, by its name
     *
     * @return array<string, ScheduledEvent>
     */
    private function tasks(): array
    {
        $tasks = [];

        foreach (app(Schedule::class)->events() as $event) {
            if (preg_match('/treasury:[a-z-]+/', $event->description.' '.$event->command, $name) === 1) {
                $tasks[$name[0]] = $event;
            }
        }

        ksort($tasks);

        return $tasks;
    }

    private function aNightGoesBy(): void
    {
        foreach ($this->tasks() as $name => $event) {
            $event instanceof CallbackEvent ? $event->run($this->app) : Artisan::call($name);
        }
    }

    /**
     * @return list<string> the id of the line of each text, of March 2026
     */
    private function bankSays(string ...$texts): array
    {
        $bank = TreasuryAccountModel::query()->sole()->id;
        $moves = array_map(static fn (string $text): array => ['260304', -1_000, $text], array_values($texts));
        $this->importFile($bank, $this->norma43($this->norma43Account($moves)), fileAccount: 0);

        return array_values(TreasuryStatementLineModel::query()->orderBy('position')->pluck('id')->all());
    }

    private function anEntryOfTheHistory(string $at, string $name): void
    {
        DB::table('treasury_changes')->insert(['id' => (string) Str::uuid7(), 'subject_type' => 'entry', 'subject_id' => $this->subject($name), 'action' => 'updated', 'changes' => '[]', 'created_at' => $at]);
    }

    private function subject(string $name): string
    {
        return ['before' => '0197b1f0-0000-7000-8000-00000000000a', 'after' => '0197b1f0-0000-7000-8000-00000000000b'][$name];
    }
}
