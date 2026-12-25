<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\PersonalData;

use App\Domain\Payments\PaymentNotice;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\DTOs\NameRemovalDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\NameRemovalRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Notifications\GrantDeadlineNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

final class NameRemovalTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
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
        $this->anActivity(str_repeat('x', 69).' Ana García');

        $this->removeAll();

        $names = DB::table('treasury_activities')->pluck('name')->sort()->values()->all();
        $this->assertSame(['Fiesta de '.self::GONE, 'Fiesta de '.self::GONE.' 2'], array_slice($names, 0, 2));
        $this->assertSame(80, mb_strlen((string) $names[2]));
    }

    public function test_a_text_that_would_not_fit_is_cut(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Ana García '.str_repeat('x', 189));

        $this->removeAll();

        $this->assertSame(200, mb_strlen(TreasuryEntryModel::query()->findOrFail($entry->id)->concept));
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

    public function test_the_notices_of_a_grant_that_said_it_go(): void
    {
        $this->registerOnAdminPanel([TreasuryGrantResource::class]);
        $this->firstYear();
        $grant = $this->aGrant(status: GrantStatus::Granted, reference: 'Beca Ana García');
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        TreasuryGrantModel::query()->whereKey($grant->id)->update(['justify_by' => '2026-06-20']);
        $user->notify(new GrantDeadlineNotification($grant->id, '2026-06-20'));
        $this->assertDatabaseHas('site_notifications', ['user_id' => $user->id]);

        $this->removeAll();

        $this->assertDatabaseMissing('site_notifications', ['user_id' => $user->id]);
    }

    public function test_an_automatic_entry_keeps_its_figures_when_its_source_still_says_the_name(): void
    {
        InMemoryPaymentSource::install($this->app);
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->followPayments();
        $this->paid(concept: 'Cuota de Ana García');
        $this->announce(PaymentNotice::Recorded);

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
