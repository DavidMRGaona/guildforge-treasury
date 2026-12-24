<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\PrivateFiles\PrivateFileKind;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\DTOs\GrantExpenseDTO;
use Modules\Treasury\Application\DTOs\GrantMovementDTO;
use Modules\Treasury\Application\DTOs\GrantNoticeDTO;
use Modules\Treasury\Application\DTOs\OtherGrantDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What a grant is justified with, and what is told about it
 */
final class GrantAccountTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_it_lists_every_expense_of_the_activity_with_what_is_of_the_grant(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: '2026/99');
        $elsewhere = $this->anActivity('Local social');
        $this->spent($grant, 30_000, 20_000, '2026-03-01', 'Trofeos', 'Premios en especie');
        $this->spent($grant, 5_000, 0, '2026-02-01', 'Carteles', 'Publicidad e imprenta');
        // Part of the rent, which is of another activity
        $this->anEntry(cents: 40_000, concept: 'Alquiler', activityId: $elsewhere->id, grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        // What is given back is no cost, of this grant or of another
        $this->anEntry(cents: 2_000, concept: 'Devuelto', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Repaid, 2_000)]);
        $this->anEntry(cents: 3_000, concept: 'Devuelto en parte', activityId: $grant->activityId, grants: [$this->share($other, GrantShareKind::Repaid, 2_500)]);
        $this->anEntry(cents: 9_000, concept: 'De otra cosa');

        $account = $this->account($grant);

        $this->assertEqualsCanonicalizing([
            ['Carteles', 5_000, 0, 5_000], ['Trofeos', 30_000, 20_000, 30_000], ['Alquiler', 40_000, 1_000, 1_000], ['Devuelto en parte', 500, 0, 500],
        ], array_map(static fn (GrantExpenseDTO $expense): array => [$expense->concept, $expense->amount->cents, $expense->shared->cents, $expense->cost()->cents], $account->expenses));
        $this->assertSame(36_500, $account->cost()->cents);
        $this->assertSame([20_000 + 1_000, 2_000], [$account->figures->spent->cents, $account->figures->repaid->cents]);
        // Compared with the budget, what it cost is the same: nothing given back, and the part of the rent
        $this->assertSame($account->cost()->cents, $account->settlement->actual(CategoryType::Expense)->cents);
        $this->assertSame(['Premios en especie' => 30_000, 'Alquiler del local' => 1_500, 'Publicidad e imprenta' => 5_000], array_map(static fn (Money $actual): int => $actual->cents, array_column($account->settlement->of(CategoryType::Expense), 'actual', 'name')));
        $this->assertThrows(fn () => app(GrantAccountInterface::class)->of('0190a000-0000-7000-8000-000000000000'), GrantNotFoundException::class);
    }

    public function test_it_tells_who_else_paid_for_the_activity(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: '2026/99');
        $this->aGrant($grant->activityId, GrantStatus::Requested, '2026/100');
        $this->aGrant($grant->activityId, GrantStatus::Rejected, '2026/101');
        $category = $this->usual('Subvenciones de la actividad');
        $this->income($grant, 60_000, $category, [$this->share($grant, GrantShareKind::Received, 50_000)]);
        $this->income($grant, 7_000, $category, [$this->share($other, GrantShareKind::Received, 7_000)]);
        $this->income($grant, 12_000, $this->usual('Inscripciones y aportaciones de participantes'));

        $account = $this->account($grant);

        // What came in of a grant is told with it, and what nobody has said of which, apart
        $this->assertSame(10_000, $account->unshared->cents);
        $this->assertSame(['Inscripciones y aportaciones de participantes' => 12_000], array_map(static fn (Money $amount): int => $amount->cents, $account->otherIncome));
        $this->assertSame([['Ayuntamiento · 2026/99', 100_000, 7_000]], array_map(static fn (OtherGrantDTO $one): array => [$one->label, $one->figures->granted?->cents, $one->figures->received->cents], $account->otherGrants));
        $this->assertSame(12_000 + 100_000, $account->otherFunds()->cents);
        $this->assertSame([[GrantShareKind::Received, 50_000]], array_map(static fn (GrantMovementDTO $movement): array => [$movement->kind, $movement->amount->cents], $account->movements));
    }

    public function test_the_deviations_are_those_of_the_budget_of_the_activity(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $this->spent($grant, 35_000, 0, '2026-03-01', 'Local', 'Alquiler del local');
        $this->assertNull($this->account($grant)->settlement->budget);

        $activity = BudgetOwner::activity($grant->activityId);
        $this->aDraft($activity, ['Alquiler del local' => 30_000]);
        $this->fixBudget(app(ActivityRepositoryInterface::class)->find($grant->activityId) ?? $this->fail());

        $this->assertSame([30_000, 35_000], [$this->account($grant)->settlement->planned(CategoryType::Expense)?->cents, $this->account($grant)->settlement->actual(CategoryType::Expense)->cents]);
    }

    public function test_what_was_undone_is_told_as_a_row_of_its_own(): void
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 40_000, 40_000, '2025-03-01', 'Trofeos', 'Premios en especie');
        $this->approved($year);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-03-01'), Money::fromCents(40_000), 'Contraasiento', 'Devuelto'));

        $account = $this->account($grant);
        $this->assertSame([[40_000, 40_000, 0], [-40_000, -40_000, 0]], array_map(static fn (GrantExpenseDTO $expense): array => [$expense->amount->cents, $expense->shared->cents, $expense->sharedLeft->cents], $account->expenses));
        $this->assertSame(0, $account->cost()->cents);
        // Nothing is left of it to tell anything about
        $this->assertSame([GrantNotice::NoDeadline], $this->kinds($grant));
    }

    /**
     * @param  array<string, mixed>  $change  of a grant with nothing to tell
     * @param  list<GrantNotice>  $expected
     */
    #[DataProvider('grantNotices')]
    public function test_what_is_told_of_a_grant(array $change, GrantStatus $status, array $expected): void
    {
        $this->firstYear();
        $activity = $this->anActivity();
        $grant = $this->aGrant($activity->id);
        $this->spent($grant, 9_000_000, 0, '2026-03-01', 'Local', 'Alquiler del local');
        $this->editGrant($grant->id, $this->grantData($activity->id, $status, [...$this->inTime(), 'justifyBy' => new DateTimeImmutable('2026-06-30'), ...$change]));

        $this->assertSame($expected, $this->kinds($grant));
    }

    /**
     * @return array<string, array{array<string, mixed>, GrantStatus, list<GrantNotice>}>
     */
    public static function grantNotices(): array
    {
        $day = static fn (string $day): DateTimeImmutable => new DateTimeImmutable($day);

        return [
            'nothing' => [[], GrantStatus::Granted, []],
            'no deadline' => [['justifyBy' => null], GrantStatus::Granted, [GrantNotice::NoDeadline]],
            'its last day' => [['justifyBy' => $day('2026-06-15')], GrantStatus::Granted, []],
            'its deadline is over' => [['justifyBy' => $day('2026-06-14')], GrantStatus::Granted, [GrantNotice::DeadlinePassed]],
            'justified in time' => [['justifyBy' => $day('2026-06-14')], GrantStatus::Justified, []],
            'too big for the simplified account' => [['granted' => Money::fromCents(6_000_000)], GrantStatus::Granted, [GrantNotice::TooBig]],
            'just below' => [['granted' => Money::fromCents(5_999_999)], GrantStatus::Granted, []],
            'only asked for' => [['justifyBy' => null, 'granted' => null, 'grantedOn' => null], GrantStatus::Requested, []],
            'closed' => [['justifyBy' => null], GrantStatus::Closed, []],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry  of an expense with nothing to tell but where its voucher is
     * @param  list<GrantNotice>  $expected
     */
    #[DataProvider('expenseNotices')]
    public function test_what_is_told_of_its_expenses(array $entry, array $expected): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, $this->inTime()));
        $entry = [...[
            'cents' => 1_000, 'shared' => 1_000, 'on' => '2026-03-01', 'category' => 'Alquiler del local', 'creditor' => 'Imprenta García',
            'vouchers' => [self::voucher()], 'ofActivity' => true,
        ], ...$entry];
        app(EntryServiceInterface::class)->create(new EntryDataDTO(
            kind: EntryKind::Expense,
            occurredOn: new DateTimeImmutable($entry['on']),
            accountId: $this->anAccount('Caja')->id,
            amount: Money::fromCents($entry['cents']),
            concept: 'Trofeos',
            categoryId: $this->usual($entry['category']),
            counterparty: $entry['creditor'],
            activityId: $entry['ofActivity'] ? $grant->activityId : null,
            grants: new GrantShareList($entry['shared'] === 0 ? [] : [$this->share($grant, GrantShareKind::Spent, $entry['shared'])]),
        ), new VoucherList($entry['vouchers']), null);

        $notices = array_values(array_filter($this->account($grant)->notices(new DateTimeImmutable('2026-06-15')), static fn (GrantNoticeDTO $notice): bool => $notice->expenses !== []));
        $this->assertSame($expected, array_map(static fn (GrantNoticeDTO $notice): GrantNotice => $notice->kind, $notices));
        foreach ($notices as $notice) {
            $this->assertSame(['Trofeos'], array_map(static fn (GrantExpenseDTO $expense): string => $expense->concept, $notice->expenses));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, list<GrantNotice>}>
     */
    public static function expenseNotices(): array
    {
        $link = GrantNotice::OnlyLinks;

        return [
            'only that its voucher is out of the site' => [[], [$link]],
            'nothing when it has its file' => [['vouchers' => [self::voucher(['file' => self::file()])]], []],
            'one of its vouchers without its file' => [['vouchers' => [self::voucher(['file' => self::file()]), self::voucher()]], [$link]],
            'nothing when it is not of the grant' => [['shared' => 0, 'vouchers' => [], 'creditor' => null], []],
            'paid after the deadline' => [['on' => '2026-06-11'], [GrantNotice::PaidLate, $link]],
            'paid on its last day' => [['on' => '2026-06-10'], [$link]],
            'issued before it runs' => [['vouchers' => [self::voucher(['issuedOn' => new DateTimeImmutable('2026-01-31')])]], [GrantNotice::IssuedOutside, $link]],
            'issued after it runs' => [['vouchers' => [self::voucher(), self::voucher(['issuedOn' => new DateTimeImmutable('2026-06-01')])]], [GrantNotice::IssuedOutside, $link]],
            'issued on its first and last days' => [['vouchers' => [self::voucher(['issuedOn' => new DateTimeImmutable('2026-02-01')]), self::voucher(['issuedOn' => new DateTimeImmutable('2026-05-31')])]], [$link]],
            'no voucher' => [['vouchers' => []], [GrantNotice::Incomplete]],
            'nobody paid' => [['creditor' => null], [GrantNotice::Incomplete, $link]],
            'no tax number' => [['vouchers' => [self::voucher(['issuerTaxId' => null])]], [GrantNotice::Incomplete, $link]],
            'no document number' => [['vouchers' => [self::voucher(['documentNumber' => null])]], [GrantNotice::Incomplete, $link]],
            'no day' => [['vouchers' => [self::voucher(['issuedOn' => null])]], [GrantNotice::Incomplete, $link]],
            'a big prize' => [['cents' => 30_001, 'category' => 'Premios en especie'], [$link, GrantNotice::BigPrize]],
            'a prize of 300 euros' => [['cents' => 30_000, 'category' => 'Premios en especie'], [$link]],
            'of another activity' => [['ofActivity' => false], [GrantNotice::OtherActivity, $link]],
        ];
    }

    public function test_spending_more_than_granted_is_told(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $this->spent($grant, 200_000, 100_000, '2026-03-01', 'Trofeos', 'Alquiler del local');
        $this->assertNotContains(GrantNotice::OverGranted, $this->kinds($grant));

        $this->spent($grant, 1, 1, '2026-03-01', 'Más', 'Alquiler del local');
        $this->assertContains(GrantNotice::OverGranted, $this->kinds($grant));
    }

    /**
     * Article 19.3: never more than the activity costs, counting what others gave for it
     */
    public function test_more_money_than_the_activity_costs_is_told(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, $this->inTime()));
        $over = fn (): bool => in_array(GrantNotice::OverCost, $this->kinds($grant), true);
        $this->spent($grant, 150_000, 0, '2026-03-01', 'Local', 'Alquiler del local');
        $this->income($grant, 50_000, $this->usual('Donaciones'));
        $this->assertFalse($over());

        $extra = $this->income($grant, 1, $this->usual('Donaciones'));
        $this->assertTrue($over());
        $this->deleteEntry($extra->id);

        // Another grant counts from the day it is granted, before any of it comes in
        $other = $this->aGrant($grant->activityId, GrantStatus::Requested, '2026/99');
        $this->assertFalse($over());
        $this->editGrant($other->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['reference' => '2026/99', 'granted' => Money::fromCents(10_000)]));
        $this->assertTrue($over());

        // What is given back does not count
        $this->anEntry(cents: 10_000, grants: [$this->share($grant, GrantShareKind::Repaid, 10_000)]);
        $this->assertFalse($over());
    }

    public function test_what_another_grant_pays_out_of_the_activity_is_a_cost_too(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: '2026/99');
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, [...$this->inTime(), 'granted' => Money::fromCents(90_000)]));
        $this->editGrant($other->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['reference' => '2026/99', 'granted' => Money::fromCents(50_000)]));
        $over = fn (): bool => in_array(GrantNotice::OverCost, $this->kinds($grant), true);
        $this->spent($grant, 100_000, 0, '2026-03-01', 'Jornadas', 'Alquiler del local');
        $this->assertTrue($over());

        $rent = $this->anEntry(cents: 80_000, concept: 'Alquiler general', grants: [$this->share($other, GrantShareKind::Spent, 40_000)]);
        $this->assertFalse($over());
        $this->assertSame([100_000, 40_000], [$this->account($grant)->cost()->cents, $this->account($grant)->spentElsewhere->cents]);

        $this->editEntry($rent->id, $this->entryData(cents: 80_000, grants: [$this->share($other, GrantShareKind::Spent, 39_999)]));
        $this->assertTrue($over());
    }

    public function test_income_of_a_grant_nobody_shared_is_told_and_not_counted_twice(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, [...$this->inTime(), 'justifyBy' => new DateTimeImmutable('2026-06-30')]));
        $this->spent($grant, 100_000, 0, '2026-03-01', 'Jornadas', 'Alquiler del local');
        $category = $this->usual('Subvenciones de la actividad');
        $payment = $this->income($grant, 60_000, $category);

        $this->assertSame([GrantNotice::UnsharedIncome], $this->kinds($grant));
        $this->assertSame([[], 60_000], [$this->account($grant)->otherIncome, $this->account($grant)->unshared->cents]);

        $this->editEntry($payment->id, $this->entryData(EntryKind::Income, 60_000, categoryId: $category, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Received, 60_000)]));
        $this->assertSame([], $this->kinds($grant));
    }

    public function test_income_of_a_grant_of_another_activity_is_other_income(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $foreign = $this->aGrant($this->anActivity('Local social')->id, reference: '2026/50');
        $this->income($grant, 9_000, $this->usual('Subvenciones de la actividad'), [$this->share($foreign, GrantShareKind::Received, 8_000)]);

        $account = $this->account($grant);
        $this->assertSame([['Subvenciones de la actividad' => 8_000], 1_000], [array_map(static fn (Money $amount): int => $amount->cents, $account->otherIncome), $account->unshared->cents]);
    }

    public function test_without_an_end_it_is_over_when_it_had_to_be_justified(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $until = fn (string $day): Grant => $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['justifyBy' => new DateTimeImmutable($day)]));
        $this->spent($grant, 1_000, 0, '2026-03-01', 'Local', 'Alquiler del local');

        $until('2026-06-15');
        $this->assertNotContains(GrantNotice::OverCost, $this->kinds($grant));
        $until('2026-06-14');
        $this->assertContains(GrantNotice::OverCost, $this->kinds($grant));
    }

    public function test_what_is_left_of_a_reversed_expense_is_told(): void
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 40_000, 40_000, '2025-03-01', 'Trofeos', 'Premios en especie');
        $this->approved($year);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-03-01'), Money::fromCents(15_000), 'Contraasiento', 'Uno devuelto'));

        $incomplete = array_values(array_filter($this->account($grant)->notices(new DateTimeImmutable('2026-06-15')), static fn (GrantNoticeDTO $notice): bool => $notice->kind === GrantNotice::Incomplete));
        // The one entered, by what is left of it; never its reversal
        $this->assertSame([['Trofeos', 25_000, false]], array_map(static fn (GrantExpenseDTO $expense): array => [$expense->concept, $expense->sharedLeft->cents, $expense->isReversal], $incomplete[0]->expenses ?? []));
    }

    public function test_while_the_activity_goes_on_what_it_will_cost_is_what_its_budget_says(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $until = fn (string $day): Grant => $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['runsUntil' => new DateTimeImmutable($day)]));
        $over = fn (): bool => in_array(GrantNotice::OverCost, $this->kinds($grant), true);
        $this->spent($grant, 1_000, 0, '2026-03-01', 'Local', 'Alquiler del local');

        // Nobody knows yet
        $until('2026-06-15');
        $this->assertFalse($over());

        $owner = BudgetOwner::activity($grant->activityId);
        $activity = app(ActivityRepositoryInterface::class)->find($grant->activityId) ?? $this->fail();
        $this->aDraft($owner, ['Alquiler del local' => 100_000]);
        $this->fixBudget($activity);
        $this->assertFalse($over());
        $this->aDraft($owner, ['Alquiler del local' => 99_999]);
        $this->fixBudget($activity);
        $this->assertTrue($over());

        // Over, only what it cost counts
        $this->aDraft($owner, ['Alquiler del local' => 100_000]);
        $this->fixBudget($activity);
        $until('2026-06-14');
        $this->assertTrue($over());
    }

    /**
     * @return array<string, mixed>
     */
    private function inTime(): array
    {
        return ['runsFrom' => new DateTimeImmutable('2026-02-01'), 'runsUntil' => new DateTimeImmutable('2026-05-31'), 'justifyBy' => new DateTimeImmutable('2026-06-10')];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private static function voucher(array $change = []): Voucher
    {
        return new Voucher(...[...[
            'id' => null, 'url' => 'https://example.com/factura.pdf', 'documentNumber' => 'F-1', 'issuedOn' => new DateTimeImmutable('2026-02-20'), 'issuerTaxId' => 'B12345674',
        ], ...$change]);
    }

    private static function file(): VoucherFile
    {
        return new VoucherFile(VoucherFile::FOLDER.'0193f0e8-0000-7000-8000-000000000001', PrivateFileKind::Pdf, 10);
    }

    private function spent(Grant $grant, int $cents, int $shared, string $on, string $concept, string $category): Entry
    {
        return $this->anEntry(cents: $cents, on: $on, categoryId: $this->usual($category), concept: $concept, activityId: $grant->activityId, grants: $shared === 0 ? [] : [$this->share($grant, GrantShareKind::Spent, $shared)]);
    }

    /**
     * @param  list<GrantShare>  $grants
     */
    private function income(Grant $grant, int $cents, string $categoryId, array $grants = []): Entry
    {
        return $this->anEntry(EntryKind::Income, $cents, categoryId: $categoryId, activityId: $grant->activityId, grants: $grants);
    }

    private function account(Grant $grant): GrantAccountDTO
    {
        return app(GrantAccountInterface::class)->of($grant->id);
    }

    /**
     * @return list<GrantNotice>
     */
    private function kinds(Grant $grant): array
    {
        return array_map(static fn (GrantNoticeDTO $notice): GrantNotice => $notice->kind, $this->account($grant)->notices(new DateTimeImmutable('2026-06-15')));
    }
}
