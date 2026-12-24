<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;
use Throwable;

/**
 * Closing, reopening and approving a year, and its report
 */
final class ClosingServiceTest extends ModuleTestCase
{
    use CreatesTreasury;
    use UsesUtcStorage;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-02-01 10:00:00');
        $this->bank = $this->anAccount();
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 10_000]));
        $this->anEntry(cents: 3_000, on: '2026-06-01');
    }

    public function test_it_is_closed_the_day_after_its_last_one_in_the_display_zone(): void
    {
        $this->useUtcStorage();
        $this->travelTo('2026-12-31 22:59:00');
        $this->assertSame(FiscalYearRefusal::NotOver, $this->closings()->closingRefusal($this->year->id));
        $this->assertRefused(FiscalYearRefusal::NotOver, fn () => $this->close());

        // 23:00 UTC on New Year's Eve is already 2027 in Madrid
        $this->travelTo('2026-12-31 23:00:00');
        $this->assertNull($this->closings()->closingRefusal($this->year->id));
        $this->assertSame(FiscalYearStatus::Closed, $this->close()->status);
    }

    public function test_what_changed_since_it_was_read_is_never_closed_unseen(): void
    {
        $read = $this->read();
        $this->anEntry(cents: 500, on: '2026-06-02');

        $this->assertRefused(FiscalYearRefusal::ChangedMeanwhile, fn () => $this->closings()->close($this->year->id, $read, null));
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'open']);
        $this->assertDatabaseCount('treasury_annual_accounts', 0);
    }

    public function test_accounts_that_do_not_balance_are_never_closed(): void
    {
        // What no service does: the balance of the account and the result say something different
        TreasuryEntryModel::query()->sole()->update(['settled_cents' => -100]);
        $log = Log::spy();

        $this->assertRefused(FiscalYearRefusal::DoesNotBalance, fn () => $this->close());

        $log->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context === ['fiscal_year_id' => $this->year->id, 'gap_cents' => -100]);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'open']);
    }

    public function test_a_closed_year_says_the_same_whatever_changes_after(): void
    {
        $category = $this->usual('Alquiler del local');
        $before = $this->closings()->show($this->year->id)->accounts->toJson();
        $this->close();

        $this->editCategory($category, new CategoryDataDTO('Local social', CategoryType::Expense, ModelLine::Supplies));
        $this->editAccount($this->bank->id, new AccountDataDTO('Otro banco', $this->bank->type));

        $this->assertSame($before, $this->closings()->show($this->year->id)->accounts->toJson());
        $settled = app(SettlementServiceInterface::class)->ofYear($this->year->id)->lines;
        $this->assertSame([['Alquiler del local', ModelLine::OtherCosts, 3_000]], array_map(static fn ($line): array => [$line->name, $line->line, $line->actual->cents], $settled));
    }

    public function test_reopening_throws_the_copy_away_and_keeps_the_report(): void
    {
        $actor = UserModel::factory()->create()->id;
        $this->closings()->saveReport($this->year->id, new AnnualReport('Un buen año', Money::fromCents(90_000), 'Inventario del 31/12'), (new AnnualReport)->fingerprint(), $actor);
        $this->close($actor);
        $row = TreasuryAnnualAccountsModel::query()->sole();
        $this->assertSame([$actor, '2027-02-01 10:00:00'], [$row->closed_by, $row->closed_at?->format('Y-m-d H:i:s')]);

        $this->closings()->reopen($this->year->id, $actor);

        $row->refresh();
        $this->assertSame([null, null, null, 'Un buen año', 90_000], [$row->figures, $row->closed_by, $row->closed_at, $row->report, $row->inventory_cents]);
        $this->assertSame([
            ['report_written', $actor, ['annual_report: - → Un buen año', 'inventory_value: - → 90000', 'inventory_reference: - → Inventario del 31/12']],
            ['closed', $actor, ['surplus: - → -3000', 'net_worth: - → 7000']],
            ['reopened', $actor, ['surplus: -3000 → -', 'net_worth: 7000 → -']],
        ], $this->history(ChangeSubject::FiscalYear, $this->year->id));
    }

    public function test_closed_again_with_other_figures_the_following_year_starts_from_them(): void
    {
        $this->close();
        $this->assertSame([-3_000, 7_000], $this->surplusAndNetWorth($this->year));
        $this->closings()->reopen($this->year->id, null);
        $this->anEntry(cents: 1_500, on: '2026-06-02');
        $this->approved($this->year);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->anEntry(cents: 500, on: '2027-01-10');

        // 100 € less 45 €, and then less 5 €
        $this->assertSame([-4_500, 5_500], $this->surplusAndNetWorth($this->year));
        $this->assertSame([-500, 5_000], $this->surplusAndNetWorth($second));
        $this->assertSame(-4_500, $this->closings()->show($second->id)->accounts->balance->earlierSurplus->cents);
    }

    /**
     * @return array<string, array{string|null}> what is there in the place of the copy
     */
    public static function damaged(): array
    {
        return ['nothing' => [null], 'no accounts' => ['"x"'], 'of another format' => ['{"format":99}'], 'with something missing' => ['{"format":1,"year":{"label":"2026"}}'], 'with a day that is none' => ['{"format":1,"year":{"label":"2026","starts_on":"x","ends_on":"y"}}']];
    }

    #[DataProvider('damaged')]
    public function test_a_copy_that_cannot_be_read_is_never_worked_out_again_and_the_year_may_be_reopened(?string $figures): void
    {
        $this->close();
        TreasuryAnnualAccountsModel::query()->sole()->update(['figures' => $figures]);
        $log = Log::spy();

        $this->assertUnavailable(fn () => $this->closings()->show($this->year->id));
        $this->assertUnavailable(fn () => app(SettlementServiceInterface::class)->ofYear($this->year->id));
        $this->assertUnavailable(fn () => $this->closings()->approve($this->year->id, new DateTimeImmutable('2027-01-20'), 'Acta', 'read', null));
        $log->shouldHaveReceived('error')->times(3)->withArgs(fn (string $message, array $context): bool => $context['fiscal_year_id'] === $this->year->id);

        $this->closings()->reopen($this->year->id, null);
        $this->assertSame(['reopened', null, []], array_last($this->history(ChangeSubject::FiscalYear, $this->year->id)));
        $this->assertSame(FiscalYearStatus::Closed, $this->close()->status);
        $this->assertSame([-3_000, 7_000], $this->surplusAndNetWorth($this->year));
    }

    public function test_a_year_is_never_worked_out_over_one_that_cannot_be_read(): void
    {
        $this->approved($this->year);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        TreasuryAnnualAccountsModel::query()->sole()->update(['figures' => '{}']);

        $this->assertUnavailable(fn () => $this->closings()->show($second->id));
    }

    public function test_the_assembly_approves_what_was_read_with_its_day_and_its_minutes(): void
    {
        $this->close();
        $read = $this->read();
        $approve = fn (string $on, string $read, string $minutes = ' Acta 3/2027 ') => $this->closings()->approve($this->year->id, new DateTimeImmutable($on), $minutes, $read, null);

        $this->assertRefused(FiscalYearRefusal::AssemblyBeforeEnd, fn () => $approve('2026-12-31', $read));
        $this->assertRefused(FiscalYearRefusal::AssemblyInFuture, fn () => $approve('2027-02-02', $read));
        $this->assertRefused(FiscalYearRefusal::ChangedMeanwhile, fn () => $approve('2027-01-20', 'another'));
        $this->assertThrows(fn () => $approve('2027-01-20', $read, " \u{00A0} "), \InvalidArgumentException::class);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'closed']);

        $approve('2027-01-20', $read);

        $row = TreasuryAnnualAccountsModel::query()->sole();
        $this->assertSame(['2027-01-20', 'Acta 3/2027'], [$row->assembly_on?->format('Y-m-d'), $row->minutes]);
        $this->assertRefused(FiscalYearRefusal::Approved, fn () => $this->closings()->reopen($this->year->id, null));
        $this->assertRefused(FiscalYearRefusal::Approved, fn () => $this->closings()->saveReport($this->year->id, new AnnualReport('Otra cosa'), (new AnnualReport)->fingerprint(), null));
        $this->assertSame(['assembly_on: - → 2027-01-20', 'minutes: - → Acta 3/2027'], $this->history(ChangeSubject::FiscalYear, $this->year->id)[1][2]);
    }

    public function test_the_report_is_part_of_what_is_approved_and_nobody_writes_over_another(): void
    {
        $this->close();
        $read = $this->read();
        $empty = (new AnnualReport)->fingerprint();
        $this->closings()->saveReport($this->year->id, new AnnualReport('Uno'), $empty, null);

        $this->assertRefused(FiscalYearRefusal::ChangedMeanwhile, fn () => $this->closings()->saveReport($this->year->id, new AnnualReport('Otro'), $empty, null));
        $this->assertRefused(FiscalYearRefusal::ChangedMeanwhile, fn () => $this->closings()->approve($this->year->id, new DateTimeImmutable('2027-01-20'), 'Acta', $read, null));

        // Saved as it was, there is nothing to tell
        $this->closings()->saveReport($this->year->id, new AnnualReport('Uno '), (new AnnualReport('Uno'))->fingerprint(), null);
        $this->assertCount(2, $this->history(ChangeSubject::FiscalYear, $this->year->id));
    }

    public function test_a_year_opened_by_mistake_goes_with_its_report(): void
    {
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->closings()->saveReport($second->id, new AnnualReport('Nada'), (new AnnualReport)->fingerprint(), null);

        app(FiscalYearServiceInterface::class)->delete($second->id, null);

        $this->assertDatabaseCount('treasury_annual_accounts', 0);
    }

    /**
     * @return array{int, int}
     */
    private function surplusAndNetWorth(FiscalYear $year): array
    {
        $balance = $this->closings()->show($year->id)->accounts->balance;

        return [$balance->surplus->cents, $balance->netWorth()->cents];
    }

    private function assertUnavailable(\Closure $do): void
    {
        $this->assertThrows($do, AnnualAccountsUnavailableException::class);
    }

    private function closings(): ClosingServiceInterface
    {
        return app(ClosingServiceInterface::class);
    }

    private function read(): string
    {
        return $this->closings()->show($this->year->id)->fingerprint();
    }

    private function close(?string $actorId = null): FiscalYear
    {
        return $this->closings()->close($this->year->id, $this->read(), $actorId);
    }

    private function assertRefused(FiscalYearRefusal $reason, \Closure $do): void
    {
        $this->assertThrows($do, static fn (Throwable $refused): bool => $refused instanceof FiscalYearRefusedException && $refused->reason === $reason);
    }
}
