<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\ShortfallDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the entries of the ledger mean for everything else: balances, vouchers, and what can no
 * longer be deleted or changed
 */
final class LedgerRulesTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
    }

    public function test_the_balance_of_an_account_is_what_it_opened_with_and_its_entries(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 10_000, $this->cash->id => 500]));
        $unused = $this->anAccount('Otra');
        $this->anEntry(cents: 1_000, on: '2026-02-01');
        $this->anEntry(EntryKind::Income, 300, '2026-02-02', $this->cash->id);
        $this->anEntry(EntryKind::Transfer, 2_000, '2026-02-03', toAccountId: $this->cash->id);

        $cents = static fn (array $balances): array => array_map(static fn (Money $balance): int => $balance->cents, $balances);
        $this->assertEquals([$this->bank->id => 7_000, $this->cash->id => 2_800, $unused->id => 0], $cents($this->balances()->accounts()));
        $this->assertEquals([$this->bank->id => 9_000, $this->cash->id => 800, $unused->id => 0], $cents($this->balances()->accounts(new DateTimeImmutable('2026-02-02'))));
    }

    public function test_what_is_left_of_a_loan_a_deposit_and_money_of_others(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0], [$this->equity(EquityKind::Loan, 'Préstamo', 5_000)]));
        $loan = $this->usual('Préstamo');
        $deposit = $this->anEquityCategory('Fianza', EquityKind::Deposit)->id;
        $order = $this->anEquityCategory('Pedido', EquityKind::ThirdParty)->id;

        foreach ([
            [$loan, EquityMovement::LoanRepaid, 2_000], [$loan, EquityMovement::LoanReceived, 100], [$deposit, EquityMovement::DepositGiven, 700],
            [$deposit, EquityMovement::DepositRecovered, 300], [$order, EquityMovement::ThirdPartyCollected, 900], [$order, EquityMovement::ThirdPartyHandedOver, 900],
        ] as [$category, $movement, $cents]) {
            $this->anEntry(EntryKind::Equity, $cents, categoryId: $category, movement: $movement);
        }

        $left = $this->balances()->equity();
        $this->assertSame([3_100, 400, 0], [$left[$loan]->cents, $left[$deposit]->cents, $left[$order]->cents]);
        $this->assertSame(5_000, $this->balances()->equity(new DateTimeImmutable('2026-02-28'))[$loan]->cents);
    }

    public function test_a_cash_box_below_zero_some_day_is_told_and_never_refused(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 500]));
        $loan = $this->anEquityCategory()->id;
        // The day it is more, and the next it is short, though it ends above zero
        $this->anEntry(EntryKind::Income, 100, '2026-02-01', $this->cash->id);
        $this->anEntry(cents: 1_800, on: '2026-02-02', accountId: $this->cash->id);
        $this->anEntry(EntryKind::Income, 5_000, '2026-02-03', $this->cash->id);
        // A bank may be overdrawn; more repaid than was lent cannot be
        $this->anEntry(EntryKind::Equity, 50, categoryId: $loan, movement: EquityMovement::LoanRepaid);

        $this->assertSame([['Caja', -1_200, '2026-02-02'], ['Préstamo', -50, null]], $this->told());
    }

    public function test_a_cash_box_is_told_only_while_it_may_still_be_put_right(): void
    {
        $first = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 0, $this->cash->id => 5_000]));
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->anEntry(cents: 7_000, on: '2025-02-01', accountId: $this->cash->id);
        $this->assertSame([['Caja', -2_000, '2025-02-01']], $this->told());

        // Approved as it is, and not touched since: told from the first day it may be put right
        $this->approved($first);
        $this->assertSame([['Caja', -2_000, '2026-01-01']], $this->told());

        $this->anEntry(EntryKind::Income, 2_500, '2026-02-01', $this->cash->id);
        $this->assertSame([], $this->told());

        // And the one of the approved year does not hide another
        $this->anEntry(cents: 600, on: '2026-03-01', accountId: $this->cash->id);
        $this->anEntry(EntryKind::Income, 9_000, '2026-03-02', $this->cash->id);
        $this->assertSame([['Caja', -100, '2026-03-01']], $this->told());
    }

    public function test_a_transfer_counts_for_the_cash_box_it_leaves_and_for_the_one_it_goes_to(): void
    {
        $other = $this->anAccount('Hucha', AccountType::Cash);
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 5_000, $other->id => 0]));
        $this->anEntry(EntryKind::Transfer, 6_000, '2026-02-02', $this->cash->id, $other->id);
        // Before the money got there, and more than what got there
        $this->anEntry(cents: 100, on: '2026-02-01', accountId: $other->id);
        $this->assertSame([['Caja', -1_000, '2026-02-02'], ['Hucha', -100, '2026-02-01']], $this->told());

        $this->anEntry(EntryKind::Income, 1_000, '2026-01-31', $this->cash->id);
        $this->anEntry(EntryKind::Income, 100, '2026-01-31', $other->id);
        $this->assertSame([], $this->told());
        $this->anEntry(cents: 6_001, on: '2026-02-03', accountId: $other->id);
        $this->assertSame([['Hucha', -1, '2026-02-03']], $this->told());
    }

    public function test_a_transfer_undone_leaves_both_accounts_as_they_were(): void
    {
        $first = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 10_000, $this->cash->id => 0]));
        app(FiscalYearServiceInterface::class)->openNext(null);
        $transfer = $this->anEntry(EntryKind::Transfer, 3_000, '2025-02-01', $this->bank->id, $this->cash->id);
        $this->approved($first);
        $held = fn (): array => array_map(static fn (Money $balance): int => $balance->cents, array_values($this->balances()->accounts()));
        $this->assertEqualsCanonicalizing([7_000, 3_000], $held());

        $this->reverse($transfer->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-01'), Money::fromCents(3_000), 'Contraasiento', 'No se hizo'));

        $this->assertSame([10_000, 0], [$this->balances()->accounts()[$this->bank->id]->cents, $this->balances()->accounts()[$this->cash->id]->cents]);
        $this->assertSame(3_000, $this->balances()->accounts(new DateTimeImmutable('2025-12-31'))[$this->cash->id]->cents);
    }

    public function test_an_account_with_entries_is_not_deleted(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $this->anEntry(EntryKind::Transfer, accountId: $this->bank->id, toAccountId: $this->cash->id);
        $accounts = app(AccountServiceInterface::class);

        $this->assertSame([AccountRefusal::HasEntries, AccountRefusal::HasEntries], [$accounts->deletionRefusal($this->bank->id), $accounts->deletionRefusal($this->cash->id)]);
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));
        $this->assertDatabaseHas('treasury_accounts', ['id' => $this->cash->id, 'is_active' => false]);
    }

    public function test_a_category_with_entries_keeps_its_type_and_may_change_its_line(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $rent = $this->aCategory('Sede');
        $this->anEntry(categoryId: $rent->id);

        $this->assertSame(CategoryRefusal::HasEntries, app(CategoryServiceInterface::class)->deletionRefusal($rent->id));
        $this->editCategory($rent->id, new CategoryDataDTO('Sede', CategoryType::Expense, ModelLine::Supplies, isActive: false));
        $this->expectExceptionMessage('has_entries');
        $this->editCategory($rent->id, new CategoryDataDTO('Sede', CategoryType::Income, ModelLine::Trading));
    }

    public function test_a_year_with_entries_is_not_deleted(): void
    {
        $year = $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $entry = $this->anEntry();
        $years = app(FiscalYearServiceInterface::class);

        $this->assertSame(FiscalYearRefusal::HasEntries, $years->deletionRefusal($year->id));
        $this->deleteEntry($entry->id);
        $this->assertNull($years->deletionRefusal($year->id));
    }

    public function test_a_loan_with_entries_leaves_the_opening_and_stays_in_the_catalogue(): void
    {
        $balances = [$this->bank->id => 0, $this->cash->id => 0];
        $this->firstYear(opening: $this->opening($balances, [$this->equity(EquityKind::Loan, 'Préstamo', 5_000)]));
        $loan = $this->usual('Préstamo');
        $this->anEntry(EntryKind::Equity, 2_000, categoryId: $loan, movement: EquityMovement::LoanReceived);

        $this->assertOpeningRefused(OpeningRefusal::KindFixed, fn () => $this->correct($this->opening($balances, [$this->equity(EquityKind::Deposit, 'Préstamo', 5_000, $loan)])));
        // Its name is still its own when what replaces it is something else
        $this->assertOpeningRefused(OpeningRefusal::NameTaken, fn () => $this->correct($this->opening($balances, [$this->equity(EquityKind::Deposit, 'Préstamo', 5_000)])));

        $this->correct($this->opening($balances));
        $this->assertSame($loan, $this->usual('Préstamo'));
        $this->assertSame(2_000, $this->balances()->equity()[$loan]->cents);

        // Back in the opening, it is the same one
        $this->correct($this->opening($balances, [$this->equity(EquityKind::Loan, 'Préstamo', 1_000)]));
        $this->assertSame($loan, app(OpeningServiceInterface::class)->current()?->equity[0]->categoryId);
        $this->assertSame(3_000, $this->balances()->equity()[$loan]->cents);
    }

    public function test_vouchers_change_in_an_approved_year_and_leave_their_trace(): void
    {
        $year = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $entry = $this->anEntry(on: '2025-03-01', vouchers: [new Voucher(null, 'https://example.com/a')]);
        $this->approved($year);
        $before = $this->vouchers()->of($entry->id);

        $this->vouchers()->save($entry->id, new VoucherList([
            new Voucher($before->vouchers[0]->id, 'https://example.com/a', 'F-1', new DateTimeImmutable('2025-02-28'), 'B12345678'),
            new Voucher(null, 'https://example.com/b'),
        ]), $before->fingerprint(), null);

        $after = $this->vouchers()->of($entry->id);
        $this->assertSame($before->vouchers[0]->id, $after->vouchers[0]->id);
        $this->assertSame('2025-02-28', $after->vouchers[0]->issuedOn?->format('Y-m-d'));
        $this->assertSame(['vouchers_updated', null, [
            'voucher_document_number 1: - → F-1', 'voucher_issued_on 1: - → 2025-02-28', 'voucher_issuer_tax_id 1: - → B12345678', 'voucher_url 2: - → https://example.com/b',
        ]], $this->history(ChangeSubject::Entry, $entry->id)[1]);

        try {
            $this->vouchers()->save($entry->id, new VoucherList, $before->fingerprint(), null);
            $this->fail('It should be refused');
        } catch (EntryRefusedException $refused) {
            $this->assertSame(EntryRefusal::ChangedMeanwhile, $refused->reason);
        }
        $this->vouchers()->save($entry->id, $after, $after->fingerprint(), null);
        $this->assertCount(2, $this->history(ChangeSubject::Entry, $entry->id));
    }

    public function test_what_comes_after_a_day_is_not_told_of_it(): void
    {
        $loan = $this->anEquityCategory();
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $this->anEntry(cents: 1_000, on: '2026-03-02', accountId: $this->cash->id);
        $this->anEntry(EntryKind::Equity, 500, '2026-03-03', categoryId: $loan->id, movement: EquityMovement::LoanRepaid);
        $until = fn (string $day): array => array_map(static fn (ShortfallDTO $shortfall): string => $shortfall->name, $this->balances()->shortfalls(new DateTimeImmutable($day)));

        $this->assertSame([[], [$this->cash->name->value], [$this->cash->name->value, 'Préstamo']], array_map($until, ['2026-03-01', '2026-03-02', '2026-03-03']));
    }

    public function test_a_voucher_of_another_entry_is_never_touched(): void
    {
        $this->firstYear(opening: $this->opening([$this->bank->id => 0, $this->cash->id => 0]));
        $one = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com/a')]);
        $two = $this->anEntry();
        $foreign = $this->vouchers()->of($one->id)->vouchers[0]->id;

        $this->vouchers()->save($two->id, new VoucherList([new Voucher($foreign, 'https://example.com/b')]), (new VoucherList)->fingerprint(), null);

        $this->assertSame('https://example.com/a', $this->vouchers()->of($one->id)->vouchers[0]->url);
        $this->assertNotSame($foreign, $this->vouchers()->of($two->id)->vouchers[0]->id);
    }

    /**
     * @return list<array{string, int, string|null}>
     */
    private function told(): array
    {
        return array_map(static fn (ShortfallDTO $shortfall): array => [$shortfall->name, $shortfall->amount->cents, $shortfall->since?->format('Y-m-d')], $this->balances()->shortfalls());
    }

    private function balances(): TreasuryBalancesInterface
    {
        return app(TreasuryBalancesInterface::class);
    }

    private function vouchers(): VoucherServiceInterface
    {
        return app(VoucherServiceInterface::class);
    }

    private function assertOpeningRefused(OpeningRefusal $reason, callable $write): void
    {
        try {
            $write();
            $this->fail('It should be refused');
        } catch (OpeningRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
