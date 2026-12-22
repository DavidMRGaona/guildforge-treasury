<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

final class EntryServiceTest extends ModuleTestCase
{
    use CreatesTreasury;
    use UsesUtcStorage;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00:00');
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
    }

    public function test_each_kind_is_entered_in_the_year_of_its_day(): void
    {
        [$first, $second] = $this->twoYears();
        $loan = $this->anEquityCategory();
        $actor = UserModel::factory()->create();

        $expense = $this->anEntry(actorId: $actor->id);
        $income = $this->anEntry(EntryKind::Income, 2_550, '2027-06-15');
        $transfer = $this->anEntry(EntryKind::Transfer, 300, '2026-12-31', toAccountId: $this->cash->id);
        $borrowed = $this->anEntry(EntryKind::Equity, 9_000, '2027-01-01', categoryId: $loan->id, movement: EquityMovement::LoanReceived);

        $this->assertDatabaseHas('treasury_entries', [
            'id' => $expense->id, 'fiscal_year_id' => $first, 'kind' => 'expense', 'amount_cents' => 1_000, 'effect_cents' => -1_000,
            'account_id' => $this->bank->id, 'category_id' => $this->usual('Alquiler del local'), 'created_by' => $actor->id,
        ]);
        $this->assertDatabaseHas('treasury_entries', ['id' => $income->id, 'fiscal_year_id' => $second, 'effect_cents' => 2_550]);
        $this->assertDatabaseHas('treasury_entries', ['id' => $transfer->id, 'fiscal_year_id' => $first, 'effect_cents' => -300, 'to_account_id' => $this->cash->id, 'category_id' => null]);
        $this->assertDatabaseHas('treasury_entries', ['id' => $borrowed->id, 'fiscal_year_id' => $second, 'effect_cents' => 9_000, 'movement' => 'loan_received']);
        $this->assertSame([['created', $actor->id, []]], $this->history(ChangeSubject::Entry, $expense->id));
    }

    public function test_a_day_that_has_not_come_or_is_in_no_year_is_refused(): void
    {
        $this->assertRefused(EntryRefusal::NoFiscalYear, fn () => $this->anEntry());
        $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 0, $this->cash->id => 0]));

        $this->assertRefused(EntryRefusal::NoFiscalYear, fn () => $this->anEntry(on: '2025-12-31'));
        // 2027 is not open yet
        $this->assertRefused(EntryRefusal::NoFiscalYear, fn () => $this->anEntry(on: '2027-01-01'));
        $this->assertRefused(EntryRefusal::FutureDate, fn () => $this->anEntry(on: '2027-06-16'));
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertDatabaseMissing('treasury_changes', ['subject_type' => 'entry']);
    }

    public function test_today_is_the_display_zone_s(): void
    {
        $this->twoYears();
        $this->useUtcStorage();
        // 22:30 UTC is already the 16th in Madrid
        $this->travelTo('2027-06-15 22:30:00');

        $entry = $this->anEntry(on: '2027-06-16');

        $this->assertStringStartsWith('2027-06-16', (string) \DB::table('treasury_entries')->where('id', $entry->id)->value('occurred_on'));
        $this->assertRefused(EntryRefusal::FutureDate, fn () => $this->anEntry(on: '2027-06-17'));
    }

    public function test_only_what_is_active_and_of_its_kind_is_used(): void
    {
        $this->twoYears();
        $off = $this->anAccount('Antigua', isActive: false);
        $loan = $this->anEquityCategory();
        $unused = $this->aCategory('Vieja', isActive: false);
        $missing = '019b0000-0000-7000-8000-000000000000';

        foreach ([$off->id, $missing] as $account) {
            $this->assertRefused(EntryRefusal::AccountUnavailable, fn () => $this->anEntry(accountId: $account));
            $this->assertRefused(EntryRefusal::AccountUnavailable, fn () => $this->anEntry(EntryKind::Transfer, toAccountId: $account));
        }

        foreach ([$unused->id, $missing, $this->usual('Donaciones'), $loan->id] as $category) {
            $this->assertRefused(EntryRefusal::CategoryUnavailable, fn () => $this->anEntry(categoryId: $category));
        }

        // A deposit is not given out of a loan
        $this->assertRefused(EntryRefusal::CategoryUnavailable, fn () => $this->anEntry(EntryKind::Equity, categoryId: $loan->id, movement: EquityMovement::DepositGiven));
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_a_change_is_kept_with_who_made_it_and_what_it_said(): void
    {
        [, $second] = $this->twoYears();
        [$ana, $leo] = UserModel::factory()->count(2)->create()->all();
        $entry = $this->anEntry(actorId: $ana->id);

        $this->editEntry($entry->id, $this->entryData(EntryKind::Income, 1_250, '2027-02-01', $this->cash->id, concept: 'Otra cosa', counterparty: 'Imprenta'), $leo->id);
        $this->editEntry($entry->id, $this->entryData(EntryKind::Income, 1_250, '2027-02-01', $this->cash->id, concept: 'Otra cosa', counterparty: 'Imprenta'), $leo->id);

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'fiscal_year_id' => $second, 'effect_cents' => 1_250, 'created_by' => $ana->id]);
        $this->assertSame([
            ['created', $ana->id, []],
            ['updated', $leo->id, [
                'kind: expense → income', 'occurred_on: 2026-03-01 → 2027-02-01', 'account: Banco → Caja', 'amount: 1000 → 1250',
                'category: Alquiler del local → Donaciones', 'concept: Un apunte → Otra cosa', 'counterparty: - → Imprenta',
            ]],
        ], $this->history(ChangeSubject::Entry, $entry->id));
    }

    public function test_what_was_switched_off_since_is_kept_and_not_chosen(): void
    {
        $this->twoYears();
        $rent = $this->aCategory('Sede');
        $entry = $this->anEntry(accountId: $this->cash->id, categoryId: $rent->id);
        $other = $this->anEntry();
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));
        $this->editCategory($rent->id, new CategoryDataDTO('Sede', CategoryType::Expense, ModelLine::OtherCosts, isActive: false));

        $this->editEntry($entry->id, $this->entryData(cents: 2_000, accountId: $this->cash->id, categoryId: $rent->id));

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 2_000]);
        $this->assertRefused(EntryRefusal::AccountUnavailable, fn () => $this->editEntry($other->id, $this->entryData(accountId: $this->cash->id)));
        $this->assertRefused(EntryRefusal::CategoryUnavailable, fn () => $this->editEntry($other->id, $this->entryData(categoryId: $rent->id)));
    }

    public function test_a_change_made_on_an_older_reading_undoes_nothing(): void
    {
        $this->twoYears();
        $entry = $this->anEntry();
        $this->editEntry($entry->id, $this->entryData(cents: 2_000));

        $this->assertRefused(EntryRefusal::ChangedMeanwhile, fn () => $this->entries()->update($entry->id, $this->entryData(cents: 3_000), $entry->fingerprint(), null));

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 2_000]);
    }

    public function test_deleting_one_leaves_all_it_said(): void
    {
        $this->twoYears();
        $actor = UserModel::factory()->create();
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com/luz.pdf', 'F-1')]);

        $this->entries()->delete($entry->id, $actor->id);

        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertSame(['deleted', $actor->id, [
            'kind: expense → -', 'occurred_on: 2026-03-01 → -', 'account: Banco → -', 'amount: 1000 → -', 'category: Alquiler del local → -', 'concept: Un apunte → -',
            'voucher_url 1: https://example.com/luz.pdf → -', 'voucher_document_number 1: F-1 → -',
        ]], $this->history(ChangeSubject::Entry, $entry->id)[1]);
    }

    public function test_nothing_is_written_by_hand_in_a_closed_or_approved_year(): void
    {
        [$first] = $this->twoYears();
        $inFirst = $this->anEntry();
        $inSecond = $this->anEntry(on: '2027-02-01');
        $years = app(FiscalYearServiceInterface::class);

        foreach ([EntryRefusal::YearClosed, EntryRefusal::YearApproved] as $reason) {
            $reason === EntryRefusal::YearClosed ? $years->close($first) : $years->approve($first);

            $this->assertRefused($reason, fn () => $this->anEntry());
            $this->assertRefused($reason, fn () => $this->entries()->delete($inFirst->id, null));
            $this->assertRefused($reason, fn () => $this->editEntry($inFirst->id, $this->entryData(accountId: $this->cash->id)));
            $this->assertRefused($reason, fn () => $this->editEntry($inFirst->id, $this->entryData(concept: 'Solo el texto')));
            // Neither out of it nor into it
            $this->assertRefused($reason, fn () => $this->editEntry($inFirst->id, $this->entryData(on: '2027-02-01')));
            $this->assertRefused($reason, fn () => $this->editEntry($inSecond->id, $this->entryData(on: '2026-03-01')));
        }

        $this->assertDatabaseHas('treasury_entries', ['id' => $inFirst->id, 'fiscal_year_id' => $first, 'concept' => 'Un apunte']);
        $this->assertStringStartsWith('2027-02-01', (string) \DB::table('treasury_entries')->where('id', $inSecond->id)->value('occurred_on'));
    }

    public function test_an_entry_of_an_approved_year_is_undone_in_the_oldest_open_one(): void
    {
        [$first, $second] = $this->twoYears();
        $entry = $this->anEntry(cents: 5_000, accountId: $this->cash->id);
        $this->approve($first);
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));
        $actor = UserModel::factory()->create();

        $reversal = $this->reverse($entry->id, $this->reversal(1_000), $actor->id);

        // The same account and category, switched off or not, with the money the other way round
        $this->assertDatabaseHas('treasury_entries', [
            'id' => $reversal->id, 'fiscal_year_id' => $second, 'kind' => 'expense', 'amount_cents' => 1_000, 'effect_cents' => 1_000,
            'account_id' => $this->cash->id, 'category_id' => $this->usual('Alquiler del local'), 'reverses_entry_id' => $entry->id,
            'notes' => 'Se apuntó de más', 'created_by' => $actor->id,
        ]);
        $this->assertSame(4_000, $this->entries()->reversalOptions($entry->id)?->left->cents);
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 5_000]);
    }

    public function test_a_transfer_and_a_loan_are_undone_too(): void
    {
        [$first] = $this->twoYears();
        $loan = $this->anEquityCategory();
        $transfer = $this->anEntry(EntryKind::Transfer, toAccountId: $this->cash->id);
        $borrowed = $this->anEntry(EntryKind::Equity, categoryId: $loan->id, movement: EquityMovement::LoanReceived);
        $this->approve($first);

        $this->assertSame(1_000, $this->reverse($transfer->id, $this->reversal(1_000))->effect()->cents);
        $this->assertSame(-1_000, $this->reverse($borrowed->id, $this->reversal(1_000))->effect()->cents);
    }

    public function test_reversals_never_add_up_to_more_than_the_entry(): void
    {
        [$first] = $this->twoYears();
        $entry = $this->anEntry(cents: 5_000);
        $this->approve($first);

        $this->assertRefused(EntryRefusal::ReversedTooMuch, fn () => $this->reverse($entry->id, $this->reversal(5_001)));
        $one = $this->reverse($entry->id, $this->reversal(3_000));
        $this->assertRefused(EntryRefusal::ReversedTooMuch, fn () => $this->reverse($entry->id, $this->reversal(2_001)));
        $this->assertRefused(EntryRefusal::ReversedTooMuch, fn () => $this->editEntry($one->id, $this->entryData(cents: 5_001, on: '2027-03-01', notes: 'Error')));
        $this->editEntry($one->id, $this->entryData(cents: 5_000, on: '2027-03-01', notes: 'Error'));

        $this->assertSame(EntryRefusal::NothingLeft, $this->entries()->reversalRefusal($entry->id));
        $this->assertNull($this->entries()->reversalOptions($entry->id));
        // Deleted like any other of an open year, and then there is something left again
        $this->entries()->delete($one->id, null);
        $this->assertNull($this->entries()->reversalRefusal($entry->id));
    }

    public function test_a_reversal_keeps_what_it_undoes_when_it_is_changed(): void
    {
        [$first] = $this->twoYears();
        $entry = $this->anEntry();
        $this->approve($first);
        $reversal = $this->reverse($entry->id, $this->reversal(1_000));

        $this->editEntry($reversal->id, $this->entryData(EntryKind::Income, 500, '2027-04-01', $this->cash->id, concept: 'Corregido', notes: 'Era menos'));

        $this->assertDatabaseHas('treasury_entries', [
            'id' => $reversal->id, 'kind' => 'expense', 'account_id' => $this->bank->id, 'category_id' => $this->usual('Alquiler del local'),
            'amount_cents' => 500, 'effect_cents' => 500, 'concept' => 'Corregido', 'reverses_entry_id' => $entry->id,
        ]);
    }

    public function test_a_reversal_is_changed_in_its_own_year_though_an_earlier_one_was_reopened(): void
    {
        [$first, $second] = $this->twoYears();
        $entry = $this->anEntry();
        $this->approve($first);
        $years = app(FiscalYearServiceInterface::class);
        $years->close($second);
        $this->travelTo('2028-02-01 10:00:00');
        $third = $years->openNext(null)->id;
        $reversal = $this->reverse($entry->id, $this->reversal(400, '2028-01-10'));
        $years->reopen($second);

        $this->editEntry($reversal->id, $this->entryData(cents: 500, on: '2028-01-11', notes: 'Era más'));
        $this->assertDatabaseHas('treasury_entries', ['id' => $reversal->id, 'fiscal_year_id' => $third, 'amount_cents' => 500]);

        // Moved to the oldest open one, it does not come back
        $this->editEntry($reversal->id, $this->entryData(cents: 500, on: '2027-05-01', notes: 'Era más'));
        $this->assertRefused(EntryRefusal::NotInOldestOpenYear, fn () => $this->editEntry($reversal->id, $this->entryData(cents: 500, on: '2028-01-11', notes: 'Era más')));
    }

    public function test_the_same_partial_reversal_is_not_entered_twice(): void
    {
        [$first] = $this->twoYears();
        $entry = $this->anEntry(cents: 5_000);
        $this->approve($first);
        $left = $this->entries()->reversalOptions($entry->id)->left ?? Money::zero();
        $this->entries()->reverse($entry->id, $this->reversal(1_000), $left, null);

        // Both opened the dialog when 50 € were left
        $this->assertRefused(EntryRefusal::ChangedMeanwhile, fn () => $this->entries()->reverse($entry->id, $this->reversal(1_000), $left, null));
        $this->assertDatabaseCount('treasury_entries', 2);
    }

    public function test_a_deleted_reversal_leaves_word_of_what_it_undid(): void
    {
        [$first] = $this->twoYears();
        $entry = $this->anEntry(on: '2026-03-01', concept: 'Imprenta');
        $this->approve($first);
        $reversal = $this->reverse($entry->id, $this->reversal(400));

        $this->entries()->delete($reversal->id, null);

        $changes = $this->history(ChangeSubject::Entry, $reversal->id)[1][2];
        $this->assertSame(['reverses_occurred_on: 2026-03-01 → -', 'reverses_concept: Imprenta → -'], array_slice($changes, 0, 2));
        $plain = $this->anEntry(on: '2027-02-01');
        $this->entries()->delete($plain->id, null);
        $this->assertStringNotContainsString('reverses', implode(' ', $this->history(ChangeSubject::Entry, $plain->id)[1][2]));
    }

    /**
     * @return iterable<string, array{EquityMovement, int}>
     */
    public static function equityMovements(): iterable
    {
        foreach (EquityMovement::cases() as $movement) {
            yield $movement->value => [$movement, $movement->isMoneyIn() ? 1_000 : -1_000];
        }
    }

    #[DataProvider('equityMovements')]
    public function test_every_movement_of_equity_is_undone_leaving_all_as_it_was(EquityMovement $movement, int $effect): void
    {
        [$first] = $this->twoYears();
        $category = $this->anEquityCategory('Movida', $movement->kind())->id;
        $entry = $this->anEntry(EntryKind::Equity, categoryId: $category, movement: $movement);
        $this->approve($first);
        $balances = app(TreasuryBalancesInterface::class);
        // What is left of it goes up when it is received, collected or given as a deposit
        $left = $movement->kind()->isOwed() ? $effect : -$effect;
        $this->assertSame([100_000 + $effect, $left], [$balances->accounts()[$this->bank->id]->cents, $balances->equity()[$category]->cents]);

        $reversal = $this->reverse($entry->id, $this->reversal(1_000));

        $this->assertSame([-$effect, $movement], [$reversal->effect()->cents, $reversal->movement]);
        $this->assertSame([100_000, 0], [$balances->accounts()[$this->bank->id]->cents, $balances->equity()[$category]->cents]);
    }

    public function test_only_what_needs_a_reversal_has_one(): void
    {
        [$first, $second] = $this->twoYears();
        $entry = $this->anEntry();
        $this->assertSame(EntryRefusal::NotApproved, $this->entries()->reversalRefusal($entry->id));
        $this->assertRefused(EntryRefusal::NotApproved, fn () => $this->reverse($entry->id, $this->reversal(1)));

        $this->approve($first);
        $this->assertRefused(EntryRefusal::YearApproved, fn () => $this->reverse($entry->id, $this->reversal(1, '2026-03-01')));
        $this->assertRefused(EntryRefusal::FutureDate, fn () => $this->reverse($entry->id, $this->reversal(1, '2027-06-16')));
        $reversal = $this->reverse($entry->id, $this->reversal(400));

        $this->approve($second);
        $this->assertSame(EntryRefusal::NoFiscalYear, $this->entries()->reversalRefusal($entry->id));
        $this->travelTo('2028-02-01 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->assertSame(EntryRefusal::IsReversal, $this->entries()->reversalRefusal($reversal->id));
        $this->assertRefused(EntryRefusal::IsReversal, fn () => $this->reverse($reversal->id, $this->reversal(1, '2028-01-02')));

        // With two open, only the oldest
        $this->travelTo('2029-02-01 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->assertRefused(EntryRefusal::NotInOldestOpenYear, fn () => $this->reverse($entry->id, $this->reversal(1, '2029-01-02')));
        $options = $this->entries()->reversalOptions($entry->id);
        $this->assertSame(['2028-01-01', '2028-12-31', 600], [$options?->from->format('Y-m-d'), $options?->to->format('Y-m-d'), $options?->left->cents]);
    }

    /**
     * 2026 and 2027, both open
     *
     * @return array{string, string}
     */
    private function twoYears(): array
    {
        $first = $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 100_000, $this->cash->id => 0]));

        return [$first->id, app(FiscalYearServiceInterface::class)->openNext(null)->id];
    }

    private function approve(string $yearId): void
    {
        $years = app(FiscalYearServiceInterface::class);
        $years->close($yearId);
        $years->approve($yearId);
    }

    private function reversal(int $cents, string $on = '2027-03-01'): ReversalDataDTO
    {
        return new ReversalDataDTO(new DateTimeImmutable($on), Money::fromCents($cents), 'Contraasiento', 'Se apuntó de más');
    }

    private function entries(): EntryServiceInterface
    {
        return app(EntryServiceInterface::class);
    }

    /**
     * @param  callable(): (Entry|null|void)  $write
     */
    private function assertRefused(EntryRefusal $reason, callable $write): void
    {
        try {
            $write();
        } catch (EntryRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);

            return;
        }

        $this->fail('It should be refused');
    }
}
