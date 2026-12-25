<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Domain\Payments\PaymentNotice;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\DTOs\NameRemovalDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\NameRemovalRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Modules\Treasury\TreasuryServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

final class NameRemovalTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use ImportsStatements;
    use InteractsWithModulePanel;

    private const string NAME = 'Ana García';

    private const string GONE = '[nombre retirado]';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();
        parent::tearDown();
    }

    public function test_it_goes_from_the_texts_from_the_history_and_from_the_accounts_approved(): void
    {
        $year = $this->aYearWithALoan();
        $this->approved($year);

        $done = $this->removeAll();

        $this->assertSame([], $this->found());
        $this->assertSame(1, $done->years);
        $this->assertDatabaseHas('treasury_categories', ['name' => 'Préstamo de '.self::GONE]);
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Presta '.self::GONE]);
        $names = array_map(static fn (BalanceItem $item): string => $item->name, app(ClosingServiceInterface::class)->show($year->id)->accounts->balance->items);
        $this->assertContains('Préstamo de '.self::GONE, $names);
        $this->assertContains('Cena de '.self::GONE, $names);
    }

    public function test_no_figure_nor_date_of_the_accounts_approved_changes(): void
    {
        $year = $this->aYearWithALoan();
        $this->approved($year);
        $before = $this->copyWithoutNames($year);
        $rows = $this->withoutTexts();

        $this->removeAll();

        $this->assertSame($before, $this->copyWithoutNames($year));
        $this->assertSame($rows, $this->withoutTexts());
        $this->assertSame(0, app(ClosingServiceInterface::class)->show($year->id)->accounts->balance->gap()->cents);
    }

    public function test_the_next_year_still_starts_from_them(): void
    {
        $year = $this->aYearWithALoan();
        $this->approved($year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);

        $this->removeAll();
        $this->travelTo('2027-03-01 10:00:00');
        $this->anEntry(EntryKind::Equity, 2_000, '2027-02-01', categoryId: TreasuryCategoryModel::query()->where('name', 'like', 'Préstamo de%')->sole()->id, movement: EquityMovement::LoanRepaid, concept: 'Devuelto');

        $accounts = app(ClosingServiceInterface::class)->show($next->id)->accounts;
        $this->assertSame(0, $accounts->balance->gap()->cents);
        $this->assertSame([3_000], array_values(array_map(
            static fn (BalanceItem $item): int => $item->amount->cents,
            array_filter($accounts->balance->items, static fn (BalanceItem $item): bool => str_starts_with($item->name, 'Préstamo de')),
        )));
    }

    public function test_the_accounts_say_that_a_name_was_taken_out_until_they_are_made_again(): void
    {
        $year = $this->aYearWithALoan();
        $this->closed($year);
        $this->assertNull($this->saidOn($year));

        $this->removeAll();
        $this->assertSame('2026-06-15 10:00', $this->saidOn($year));

        // Closed again, they never said it
        $this->reopenYear($year->id);
        $this->closed($year);
        $this->assertNull($this->saidOn($year));
    }

    public function test_the_accounts_say_nothing_when_nothing_in_them_changed(): void
    {
        $year = $this->aYearWithALoan();
        $this->approved($year);

        $done = $this->remove(static fn (NameMatchDTO $match): bool => $match->place === TextPlace::EntryConcept);

        $this->assertSame([1, 0], [$done->texts, $done->years]);
        $this->assertNull($this->accounts($year)->names_removed_at);
    }

    public function test_only_what_was_chosen_changes(): void
    {
        $this->firstYear();
        $one = $this->anEntry(concept: 'Regalo a Ana García');
        $other = $this->anEntry(concept: 'Factura de Ana García, S. L.');

        $this->remove(static fn (NameMatchDTO $match): bool => $match->recordId === $one->id);

        $this->assertDatabaseHas('treasury_entries', ['id' => $one->id, 'concept' => 'Regalo a '.self::GONE]);
        $this->assertDatabaseHas('treasury_entries', ['id' => $other->id, 'concept' => 'Factura de Ana García, S. L.']);
    }

    public function test_the_history_tells_it_once_and_neither_it_nor_the_log_says_which(): void
    {
        $user = UserModel::factory()->create();
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Regalo a Ana García');
        $this->editEntry($entry->id, $this->entryData(concept: 'Cena con Ana García', counterparty: 'Ana García'));
        $log = Log::spy();

        $this->removeAll((string) $user->id);

        $last = TreasuryChangeModel::query()->where('subject_id', $entry->id)->latest('id')->first();
        $this->assertSame(['name_removed', [], (string) $user->id], [$last?->action, $last?->changes, $last?->actor_id]);
        $this->assertCount(1, array_filter($this->history(ChangeSubject::Entry, $entry->id), static fn (array $change): bool => $change[0] === 'name_removed'));
        $this->assertStringNotContainsStringIgnoringCase('ana', json_encode($this->history(ChangeSubject::Entry, $entry->id), JSON_THROW_ON_ERROR));
        $log->shouldHaveReceived('info')->once()->withArgs(static fn (string $message, array $context): bool => array_keys($context) === ['actor_id', 'texts'] && ! str_contains($message, 'Ana'));
    }

    public function test_what_it_said_before_it_was_deleted_goes_too(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Regalo a Ana García');
        $this->deleteEntry($entry->id);

        $this->removeAll();

        $this->assertSame([], $this->found());
        $this->assertStringContainsString('concept: Regalo a '.self::GONE, json_encode($this->history(ChangeSubject::Entry, $entry->id), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_two_things_are_never_called_the_same(): void
    {
        $this->firstYear();
        $this->anActivity('Fiesta de Ana García');
        $this->anActivity('Fiesta de ANA GARCIA');

        $this->removeAll();

        $this->assertSame(['Fiesta de '.self::GONE, 'Fiesta de '.self::GONE.' 2'], DB::table('treasury_activities')->pluck('name')->sort()->values()->all());
    }

    /** Where the mark does not fit a shorter one does: whoever wrote the rest wrote it for something */
    public function test_nothing_but_the_name_is_lost_where_there_is_no_room(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Ana García '.str_repeat('x', 189));
        $this->anActivity(str_repeat('x', 69).' Ana García');

        $this->removeAll();

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'concept' => '[…] '.str_repeat('x', 189)]);
        $this->assertDatabaseHas('treasury_activities', ['name' => str_repeat('x', 69).' […]']);
    }

    public function test_where_no_mark_fits_nothing_goes(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Al '.str_repeat('x', 197));
        $this->anEntry(concept: 'Cena con Al');

        $this->assertRefused(NameRemovalRefusal::DoesNotFit, fn (): NameRemovalDTO => $this->removeAll(name: 'Al'));
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Cena con Al']);
    }

    public function test_a_tax_number_goes_whole_and_its_voucher_stays(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.org/recibo', documentNumber: 'F-1', issuerTaxId: '12.345.678-Z')]);

        $this->removeAll(name: '12345678Z');

        $voucher = app(VoucherServiceInterface::class)->of($entry->id)->vouchers[0];
        $this->assertSame([null, 'F-1'], [$voucher->issuerTaxId, $voucher->documentNumber]);
        $this->assertSame([], $this->found('12345678Z'));
        $this->assertContains(['name_removed', null, []], $this->history(ChangeSubject::Entry, $entry->id));
    }

    public function test_a_link_is_changed_where_it_is_written_and_nothing_else_goes_with_it(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García', vouchers: [new Voucher(null, 'https://example.org/ana-garcia.pdf')]);

        $this->assertRefused(NameRemovalRefusal::ByHand, fn (): NameRemovalDTO => $this->removeAll());
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Regalo a Ana García']);
    }

    public function test_nothing_goes_when_anything_chosen_changed_meanwhile(): void
    {
        $this->firstYear();
        $one = $this->anEntry(concept: 'Regalo a Ana García');
        $this->anEntry(concept: 'Cena con Ana García');
        $chosen = $this->found();
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($one): void {
            TreasuryEntryModel::query()->whereKey($one->id)->update(['concept' => 'Regalo a Ana García y a Luis']);
        }));
        $this->app->forgetInstance(NameRemovalInterface::class);

        $this->assertRefused(NameRemovalRefusal::ChangedMeanwhile, fn (): NameRemovalDTO => app(NameRemovalInterface::class)->remove(SearchedName::fromString(self::NAME), array_map(static fn (NameMatchDTO $match): string => $match->key(), $chosen), null));
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Cena con Ana García']);
    }

    public function test_a_key_made_up_is_refused(): void
    {
        $this->firstYear();
        $this->assertRefused(NameRemovalRefusal::ChangedMeanwhile, static fn (): NameRemovalDTO => app(NameRemovalInterface::class)->remove(SearchedName::fromString(self::NAME), ['made-up'], null));
    }

    public function test_something_has_to_be_chosen(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(NameRemovalInterface::class)->remove(SearchedName::fromString(self::NAME), [], null);
    }

    public function test_an_iban_goes_whole(): void
    {
        $this->anAccount('Banco', iban: 'ES9121000418450200051332');

        $this->removeAll(name: 'ES91 2100 0418 4502 0005 1332');

        $this->assertDatabaseHas('treasury_accounts', ['name' => 'Banco', 'iban' => null]);
    }

    public function test_it_goes_from_what_the_bank_wrote_and_from_why_a_line_was_discarded(): void
    {
        $bank = $this->anAccount();
        $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000]));
        $this->importFile($bank->id, $this->csv([['02/03/2026', 'BIZUM DE ANA GARCIA', '30,00', '1.030,00'], ['03/03/2026', 'COMISION', '-1,00', '1.029,00']]), $this->columns());
        app(StatementLineServiceInterface::class)->discard([TreasuryStatementLineModel::query()->where('amount_cents', -100)->sole()->id], DiscardReason::Other, 'La puso Ana García', null);

        $this->removeAll();

        $this->assertDatabaseHas('treasury_statement_lines', ['text' => 'BIZUM DE '.self::GONE]);
        $this->assertDatabaseHas('treasury_statement_lines', ['text' => 'COMISION', 'discard_note' => 'La puso '.self::GONE]);
        $this->assertContains(['name_removed', null, []], $this->history(ChangeSubject::Statement, $bank->id));
    }

    /**
     * What has no history of its own tells it in the one of what it is of
     */
    public function test_each_thing_tells_it_in_its_history(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000], pendings: [$this->pending(PendingDirection::Receivable, 'Rifa', 2_000)]));
        $pending = (string) TreasuryPendingModel::query()->sole()->id;
        $this->writeOff($pending, $year);
        $this->aCheck($bank, 100_000, note: 'La contó Ana García');
        $activity = $this->anActivity();
        $this->aDraft(BudgetOwner::activity($activity->id));
        $this->aDraft(BudgetOwner::fiscalYear($year->id));
        DB::table('treasury_write_offs')->update(['reason' => 'Lo dijo Ana García']);
        DB::table('treasury_budgets')->where('fiscal_year_id', $year->id)->update(['minutes' => 'Acta de Ana García']);
        $draft = DB::table('treasury_budgets')->where('activity_id', $activity->id)->value('id');
        DB::table('treasury_budget_lines')->where('budget_id', $draft)->limit(1)->update(['category_name' => 'Premio Ana García']);

        $this->assertSame(4, $this->removeAll()->texts);

        foreach ([[ChangeSubject::Pending, $pending], [ChangeSubject::BalanceCheck, $bank->id], [ChangeSubject::Budget, $year->id], [ChangeSubject::Budget, $activity->id]] as [$subject, $id]) {
            $this->assertContains(['name_removed', null, []], $this->history($subject, $id), $subject->value);
        }
    }

    public function test_the_report_of_a_year_still_open_says_nothing_of_it(): void
    {
        $year = $this->aYearWithALoan();
        $this->closed($year);
        $this->reopenYear($year->id);
        DB::table('treasury_annual_accounts')->update(['report' => 'Gracias a Ana García']);

        $this->assertSame(0, $this->removeAll()->years);

        $this->assertDatabaseHas('treasury_annual_accounts', ['report' => 'Gracias a '.self::GONE, 'names_removed_at' => null]);
    }

    /** The old history is deleted at night without waiting for anybody */
    public function test_nothing_goes_when_the_history_found_was_deleted_meanwhile(): void
    {
        $this->firstYear();
        $this->deleteEntry($this->anEntry(concept: 'Regalo a Ana García')->id);
        $this->anEntry(concept: 'Cena con Ana García');
        $chosen = array_map(static fn (NameMatchDTO $match): string => $match->key(), $this->found());
        $this->app->instance(NameSearchInterface::class, new class(app(NameSearchInterface::class)) implements NameSearchInterface
        {
            private int $times = 0;

            public function __construct(private readonly NameSearchInterface $search) {}

            public function find(array $names): array
            {
                $found = $this->search->find($names);

                // The last time is with everything held
                if (++$this->times === 2) {
                    DB::table('treasury_changes')->where('action', 'deleted')->delete();
                }

                return $found;
            }
        });

        $this->assertRefused(NameRemovalRefusal::ChangedMeanwhile, static fn (): NameRemovalDTO => app(NameRemovalInterface::class)->remove(SearchedName::fromString(self::NAME), $chosen, null));
        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Cena con Ana García']);
    }

    /**
     * @return array<string, array{array{granter?: string, reference?: string}, array{granter?: string, reference?: string}}>
     */
    public static function namedGrants(): array
    {
        return [
            'by its reference' => [['reference' => 'Beca Ana García'], []],
            'by whoever grants it' => [['granter' => 'Fundación Ana García'], []],
            // Only the history says it, and the notices
            'and corrected by hand since' => [['reference' => 'Beca Ana García'], ['reference' => 'Beca 2026']],
        ];
    }

    /**
     * @param  array{granter?: string, reference?: string}  $as
     * @param  array{granter?: string, reference?: string}  $corrected
     */
    #[DataProvider('namedGrants')]
    public function test_the_notices_of_a_grant_called_so_go_and_it_is_reminded_of_again(array $as, array $corrected): void
    {
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->firstYear();
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $until = ['justifyBy' => new DateTimeImmutable('2026-06-20')];
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, GrantStatus::Granted, [...$as, ...$until]), null);
        $this->assertSame(0, app(GrantRemindersInterface::class)->send());
        DB::table('user_mail_digest_items')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'category' => TreasuryServiceProvider::MAIL_GRANTS, 'line' => 'Beca Ana García', 'subject_type' => GrantDeadlineNotification::SUBJECT_TYPE, 'subject_id' => $grant->id, 'created_at' => now()]);
        $this->assertStringContainsString('Ana García', $this->bellOf($user));

        if ($corrected !== []) {
            $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, [...$corrected, ...$until]));
            $this->assertSame([TextPlace::History], array_map(static fn (NameMatchDTO $match): TextPlace => $match->place, $this->found()));
        }

        $this->removeAll();

        $this->assertSame('', $this->bellOf($user));
        $this->assertDatabaseCount('user_mail_digest_items', 0);

        $this->assertSame(0, app(GrantRemindersInterface::class)->send());
        $this->assertStringNotContainsString('Ana García', $this->bellOf($user));
        $this->assertNotSame('', $this->bellOf($user));
    }

    public function test_the_notices_of_a_grant_that_never_said_it_stay(): void
    {
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->firstYear();
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $until = ['justifyBy' => new DateTimeImmutable('2026-06-20')];
        $grant = app(GrantServiceInterface::class)->create($this->grantData($this->anActivity()->id, GrantStatus::Granted, ['purpose' => 'La lleva Ana García', ...$until]), null);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['purpose' => 'Para Ana García', ...$until]));
        app(GrantRemindersInterface::class)->send();
        $before = $this->bellOf($user);

        $this->removeAll();

        $this->assertNotSame('', $before);
        $this->assertSame($before, $this->bellOf($user));
        $this->assertDatabaseCount('treasury_grant_reminders', 1);
    }

    public function test_an_automatic_entry_keeps_its_figures_when_its_source_still_says_the_name(): void
    {
        InMemoryPaymentSource::install($this->app);
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->followPayments();
        $this->paid(concept: 'Cuota de Ana García');
        $this->announce(PaymentNotice::Recorded);

        // What the payment itself says is told in its entry
        $this->remove(static fn (NameMatchDTO $match): bool => $match->place === TextPlace::PaymentConcept);
        $this->assertContains(['name_removed', null, []], $this->history(ChangeSubject::Entry, $this->theEntry()->id));

        $this->removeAll();
        $this->assertSame([['2026-03-10', 3_000, 'Banco', 'Cuota de '.self::GONE]], $this->entered());

        app(PaymentFollowerInterface::class)->settle(InMemoryPaymentSource::TYPE, self::FEE);
        $this->assertSame([['2026-03-10', 3_000, 'Banco', 'Cuota de Ana García']], $this->entered());
    }

    private function aYearWithALoan(): FiscalYear
    {
        $year = $this->firstYear('2026-01-01', $this->opening([$this->anAccount()->id => 100_000]));
        $loan = $this->anEquityCategory('Préstamo de Ana García');
        $this->anEntry(EntryKind::Equity, 5_000, categoryId: $loan->id, movement: EquityMovement::LoanReceived, concept: 'Presta Ana García');
        $this->aPending($year, PendingDirection::Payable, concept: 'Cena de Ana García');

        return $year;
    }

    /**
     * @return list<NameMatchDTO>
     */
    private function found(string $name = self::NAME): array
    {
        return app(NameSearchInterface::class)->find([SearchedName::fromString($name)]);
    }

    private function removeAll(?string $actorId = null, string $name = self::NAME): NameRemovalDTO
    {
        return $this->remove(static fn (): bool => true, $actorId, $name);
    }

    /**
     * @param  Closure(NameMatchDTO): bool  $which
     */
    private function remove(Closure $which, ?string $actorId = null, string $name = self::NAME): NameRemovalDTO
    {
        $chosen = array_values(array_map(static fn (NameMatchDTO $match): string => $match->key(), array_filter($this->found($name), $which)));

        return app(NameRemovalInterface::class)->remove(SearchedName::fromString($name), $chosen, $actorId);
    }

    private function bellOf(UserModel $user): string
    {
        return DB::table('site_notifications')->where('user_id', $user->id)->get()->map(static fn (object $notice): string => $notice->title.' '.$notice->body)->implode(', ');
    }

    private function saidOn(FiscalYear $year): ?string
    {
        return $this->accounts($year)->names_removed_at?->format('Y-m-d H:i');
    }

    private function accounts(FiscalYear $year): TreasuryAnnualAccountsModel
    {
        return TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $year->id)->sole();
    }

    /**
     * The copy with every name blank: figures, dates, ids, and in the same order
     */
    private function copyWithoutNames(FiscalYear $year): string
    {
        $figures = json_decode((string) $this->accounts($year)->figures, true, 512, JSON_THROW_ON_ERROR);
        array_walk_recursive($figures, static function (mixed &$value, int|string $key): void {
            $value = $key === 'name' ? '' : $value;
        });

        return json_encode($figures, JSON_THROW_ON_ERROR);
    }

    private function withoutTexts(): string
    {
        return json_encode([
            DB::table('treasury_entries')->orderBy('id')->get(['id', 'fiscal_year_id', 'occurred_on', 'amount_cents', 'effect_cents', 'category_id', 'account_id', 'updated_at']),
            DB::table('treasury_pendings')->orderBy('id')->get(['id', 'amount_cents', 'category_id']),
            DB::table('treasury_annual_accounts')->get(['closed_at', 'assembly_on', 'approved_at', 'minutes', 'report']),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  Closure(): NameRemovalDTO  $do
     */
    private function assertRefused(NameRemovalRefusal $reason, Closure $do): void
    {
        try {
            $do();
            $this->fail('Nothing refused it');
        } catch (NameRemovalRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
