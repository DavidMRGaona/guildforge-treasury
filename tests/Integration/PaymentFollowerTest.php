<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\Events\PaymentAnnounced;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Jobs\PassPaymentsJob;
use Modules\Treasury\Jobs\SettlePaymentJob;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * The ledger says what the payments of other modules say: one entry in force each, whatever is
 * announced and in which order, and never one less because a source went silent
 */
final class PaymentFollowerTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        InMemoryPaymentSource::install($this->app);
        $this->accounts = $this->accountsForPayments();
        $this->year = $this->firstYear('2025-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->followPayments();
    }

    public function test_a_payment_is_an_income_of_the_fees_on_its_day(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame([['2026-03-10', 3_000, 'Banco', 'Cuota 2026']], $this->entered());
        $entry = $this->theEntry();
        $this->assertSame(ReservedCategory::MembershipFees->value, $entry->category?->reserved);
        $this->assertNull($entry->created_by);
        $this->assertNull($entry->counterparty);
        $this->assertSame([['entered', null, []]], $this->history(ChangeSubject::Entry, $entry->id));
        $this->assertDatabaseCount('treasury_payment_notices', 0);
    }

    /**
     * Its amount changes, or it goes, without asking about any share
     */
    public function test_no_grant_takes_one_whatever_becomes_of_it(): void
    {
        $this->paid(on: '2025-03-10');
        $this->announce(PaymentNotice::Recorded);
        $grant = $this->aGrant();
        $entry = $this->theEntry();
        $forged = [$this->share($grant, GrantShareKind::Received, 3_000)];

        $this->editEntry($entry->id, $this->entryData(EntryKind::Income, 3_000, '2025-03-10', categoryId: (string) $entry->category_id, notes: 'Nota', activityId: $grant->activityId, grants: $forged));
        $this->assertSame(['Nota', $entry->payment_id], [$entry->refresh()->notes, $entry->payment_id]);
        $this->assertThrows(
            fn () => app(EntryServiceInterface::class)->spendOnGrant($grant->id, [$entry->id => Money::fromCents(3_000)], null),
            static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::GrantUnavailable,
        );
        $byHand = $this->anEntry(EntryKind::Income);

        // Followed, and undone and entered again once its year is approved
        $this->paid(4_000, '2025-03-10');
        $this->announce(PaymentNotice::Changed);
        $this->approved($this->year);
        $this->paid(5_000, '2025-03-10');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([4_000, -4_000, 5_000], array_column($this->entered(), 1));
        $this->assertDatabaseCount('treasury_grant_shares', 0);
        $entries = array_map(fn (string $id): Entry => app(EntryRepositoryInterface::class)->find($id) ?? $this->fail(), TreasuryEntryModel::query()->pluck('id')->all());
        $taking = array_filter($entries, static fn (Entry $one): bool => in_array(GrantShareKind::Received, $one->shareKinds(), true));
        $this->assertSame([$byHand->id], array_column($taking, 'id'));
        $this->assertSame([$byHand->id], TreasuryEntryModel::query()->takingShares(GrantShareKind::Received)->pluck('id')->all());
    }

    #[DataProvider('methods')]
    public function test_it_goes_to_the_account_of_its_method(PaymentMethod $method, string $account): void
    {
        $this->paid(method: $method);
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame($account, $this->theEntry()->account->name);
    }

    /**
     * @return array<string, array{PaymentMethod, string}>
     */
    public static function methods(): array
    {
        return [
            'by transfer' => [PaymentMethod::BankTransfer, 'Banco'],
            'in cash' => [PaymentMethod::Cash, 'Caja'],
            'by card, which has no account chosen' => [PaymentMethod::Card, 'Por clasificar'],
            'any other way' => [PaymentMethod::Other, 'Por clasificar'],
        ];
    }

    public function test_announced_again_and_out_of_order_it_is_entered_once(): void
    {
        $this->paid();

        foreach ([PaymentNotice::Changed, PaymentNotice::Recorded, PaymentNotice::Recorded, PaymentNotice::Changed] as $notice) {
            $this->announce($notice);
        }

        $this->assertCount(1, $this->entered());
        $this->assertCount(1, $this->history(ChangeSubject::Entry, $this->theEntry()->id));
    }

    public function test_a_change_at_its_source_keeps_what_was_filed_by_hand(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $entry = $this->theEntry();
        $activity = $this->anActivity();
        $this->editEntry($entry->id, $this->entryData(cents: 1, on: '2025-01-01', accountId: $this->accounts['cash'], categoryId: $this->usual('Donaciones'), concept: 'Otro', counterparty: 'Ana', notes: 'En mano', activityId: $activity->id));

        // Only what may be changed by hand has been
        $this->assertSame([['2026-03-10', 3_000, 'Caja', 'Cuota 2026']], $this->entered());
        $this->assertNull($this->theEntry()->counterparty);

        $this->paid(2_500, '2025-12-30', concept: 'Cuota reducida');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([['2025-12-30', 2_500, 'Caja', 'Cuota reducida']], $this->entered());
        $after = $this->theEntry();
        $this->assertSame([$entry->id, $this->year->id, 'Donaciones', $activity->id, 'En mano'], [$after->id, $after->fiscal_year_id, $after->category?->name, $after->activity_id, $after->notes]);
        $this->assertSame(['followed', null, ['occurred_on: 2026-03-10 → 2025-12-30', 'amount: 3000 → 2500', 'concept: Cuota 2026 → Cuota reducida']], $this->lastChange($entry->id));
    }

    public function test_it_is_never_filed_as_a_grant_which_one_by_hand_may_be(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $grants = (string) app(CategoryRepositoryInterface::class)->reserved(ReservedCategory::Grants)?->id;

        $this->assertThrows(
            fn () => $this->editEntry($this->theEntry()->id, $this->entryData(accountId: $this->accounts['bank'], categoryId: $grants)),
            static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::AutomaticInGrants,
        );
        $this->assertSame(ReservedCategory::MembershipFees->value, $this->theEntry()->category?->reserved);

        $this->assertSame($grants, $this->anEntry(EntryKind::Income, accountId: $this->accounts['bank'], categoryId: $grants)->categoryId);
    }

    public function test_another_method_moves_it_unless_somebody_chose_its_account(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->paid(method: PaymentMethod::Cash);
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('Caja', $this->theEntry()->account->name);

        $this->editEntry($this->theEntry()->id, $this->entryData(accountId: $this->accounts['unclassified'], categoryId: $this->usual('Donaciones')));
        $this->paid(method: PaymentMethod::BankTransfer);
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('Por clasificar', $this->theEntry()->account->name);
    }

    public function test_one_annulled_at_its_source_leaves_the_ledger_and_its_trace(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $id = $this->theEntry()->id;
        app(VoucherServiceInterface::class)->save($id, new VoucherList([new Voucher(null, 'https://example.org/recibo')]), (new VoucherList)->fingerprint(), null);

        $this->annulAtItsSource();
        // One that arrives late
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([], $this->entered());
        [$action, $actor, $fields] = $this->lastChange($id);
        $this->assertSame(['annulled', null], [$action, $actor]);
        $this->assertContains('amount: 3000 → -', $fields);
        $this->assertContains('voucher_url 1: https://example.org/recibo → -', $fields);
    }

    public function test_its_vouchers_wait_with_it_and_come_back_to_the_entry_it_has_then(): void
    {
        [$first, $file] = $this->withAFile();
        $this->paid(100_000_000);
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([], $this->entered());
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => null, 'payment_id' => $this->payment()?->id]);
        $this->assertSame([], $this->store()->released);
        // Told as what they do, never as if they were deleted
        [$action, , $fields] = $this->lastChange($first);
        $this->assertSame(['taken_out', ['vouchers_waiting: - → 2']], [$action, array_values(array_filter($fields, static fn (string $field): bool => str_starts_with($field, 'voucher')))]);

        // Announced again while it waits
        $this->announce(PaymentNotice::Changed);
        $this->assertDatabaseCount('treasury_vouchers', 2);

        $this->paid(3_500);
        $this->announce(PaymentNotice::Changed);

        $entry = $this->theEntry();
        $vouchers = app(VoucherServiceInterface::class)->of($entry->id)->vouchers;
        $this->assertNotSame($first, $entry->id);
        $this->assertSame([$file->path, 'https://example.org/recibo'], [$vouchers[0]->file?->path, $vouchers[1]->url]);
        $this->assertDatabaseMissing('treasury_vouchers', ['payment_id' => $this->payment()?->id]);
        $this->assertSame(['entered', null, ['voucher_file 1: - → pdf '.$file->bytes, 'voucher_url 2: - → https://example.org/recibo']], $this->lastChange($entry->id));
        $this->assertSame([], $this->store()->released);
    }

    public function test_the_vouchers_of_one_that_waits_go_when_it_is_annulled(): void
    {
        [$entry, $file] = $this->withAFile();
        $this->paid(100_000_000);
        $this->announce(PaymentNotice::Changed);

        $this->annulAtItsSource();

        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertSame([$file->path], $this->store()->released);
        // In the history of the entry they were of, which is not there any more
        $this->assertSame(['annulled', null, ['voucher_file 1: pdf '.$file->bytes.' → -', 'voucher_url 2: https://example.org/recibo → -']], $this->lastChange($entry));
    }

    public function test_one_that_waits_without_vouchers_is_annulled_without_a_word(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $entry = $this->theEntry()->id;
        $this->paid(100_000_000);
        $this->announce(PaymentNotice::Changed);
        $this->assertStringNotContainsString('voucher', implode(' ', $this->lastChange($entry)[2]));

        $this->annulAtItsSource();

        $this->assertSame('taken_out', $this->lastChange($entry)[0]);
    }

    public function test_the_vouchers_of_one_said_to_be_before_the_first_year_wait_with_it_too(): void
    {
        [, $file] = $this->withAFile();
        $this->paid(on: '2024-12-31');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame('before_start', $this->payment()?->state);
        $this->assertDatabaseCount('treasury_vouchers', 2);
        $this->assertSame([], $this->store()->released);

        $this->paid();
        $this->announce(PaymentNotice::Changed);
        $this->assertSame($file->path, app(VoucherServiceInterface::class)->of($this->theEntry()->id)->vouchers[0]->file?->path);
    }

    public function test_the_file_of_one_annulled_goes_with_its_entry(): void
    {
        [, $file] = $this->withAFile();

        $this->annulAtItsSource();

        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertSame([$file->path], $this->store()->released);
    }

    public function test_one_said_again_after_the_assembly_leaves_its_vouchers_where_they_were(): void
    {
        [$first, $file] = $this->withAFile(on: '2025-05-01');
        $this->approved($this->year);
        $this->secondYear();
        $this->paid(4_000, '2025-05-01');
        $this->announce(PaymentNotice::Changed);

        $this->assertCount(3, $this->entered());
        $this->assertSame($file->path, app(VoucherServiceInterface::class)->of($first)->vouchers[0]->file?->path);
        $this->assertSame([], $this->store()->released);
    }

    public function test_only_the_vouchers_somebody_saw_are_deleted_while_it_waits(): void
    {
        [$entry, $file] = $this->withAFile();
        $this->paid(100_000_000);
        $this->announce(PaymentNotice::Changed);
        $id = (string) $this->payment()?->id;
        $follower = app(PaymentFollowerInterface::class);

        $this->assertRefused(PaymentRefusal::VouchersChanged, static fn () => $follower->dropVouchers($id, new VoucherList()->fingerprint(), null));
        $this->assertSame([], $this->store()->released);

        $follower->dropVouchers($id, app(VoucherRepositoryInterface::class)->keptWith($id)->fingerprint(), null);
        $this->assertSame([$file->path], $this->store()->released);
        $this->assertSame('vouchers_deleted', $this->lastChange($entry)[0]);

        // None is left
        $this->assertRefused(PaymentRefusal::VouchersChanged, static fn () => $follower->dropVouchers($id, new VoucherList()->fingerprint(), null));
    }

    public function test_one_annulled_after_the_assembly_leaves_its_vouchers_with_what_was_approved(): void
    {
        [$first, $file] = $this->withAFile(on: '2025-05-01');
        $this->approved($this->year);
        $this->annulAtItsSource();

        $this->assertCount(2, $this->entered());
        $this->assertSame($file->path, app(VoucherServiceInterface::class)->of($first)->vouchers[0]->file?->path);
        $this->assertSame([], $this->store()->released);
    }

    public function test_a_withdrawal_of_one_its_source_still_has_annuls_nothing(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->announce(PaymentNotice::Withdrawn);

        $this->assertCount(1, $this->entered());
        $this->assertDatabaseCount('treasury_payment_notices', 0);
    }

    public function test_one_annulled_and_recorded_again_is_entered_again(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->annulAtItsSource();
        $this->paid(4_000);
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame([['2026-03-10', 4_000, 'Banco', 'Cuota 2026']], $this->entered());
    }

    public function test_one_its_source_has_no_more_without_saying_so_stays_marked(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $this->announce(PaymentNotice::Changed);

        $this->assertCount(1, $this->entered());
        $this->assertNotNull($this->payment()?->unavailable_since);
        $this->assertSame(['entered', 'source_lost'], array_column($this->history(ChangeSubject::Entry, $this->theEntry()->id), 0));

        $this->paid();
        $this->announce(PaymentNotice::Changed);
        $this->assertNull($this->payment()?->unavailable_since);
    }

    public function test_a_source_that_fails_changes_nothing_and_what_was_announced_waits(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::breakDown();
        $this->annulAtItsSource();

        $this->assertCount(1, $this->entered());
        $this->assertNull($this->payment()?->unavailable_since);
        $this->assertDatabaseCount('treasury_payment_notices', 1);

        InMemoryPaymentSource::repair();
        app(PaymentFollowerInterface::class)->settle(InMemoryPaymentSource::TYPE, self::FEE);
        $this->assertSame([], $this->entered());
        $this->assertDatabaseCount('treasury_payment_notices', 0);
    }

    public function test_a_withdrawal_of_one_never_entered_leaves_nothing(): void
    {
        $this->annulAtItsSource();

        $this->assertDatabaseCount('treasury_payments', 0);
        $this->assertDatabaseCount('treasury_payment_notices', 0);
    }

    public function test_in_a_closed_year_it_is_entered_and_the_year_is_out_of_date_until_closed_again(): void
    {
        $this->closed($this->year);
        app(FiscalYearServiceInterface::class);
        $this->paid(on: '2025-12-30');
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame('2025-12-30', $this->entered()[0][0]);
        $this->assertThrows(
            fn () => $this->approveYear($this->year->id),
            static fn (Throwable $e): bool => $e instanceof FiscalYearRefusedException && $e->reason === FiscalYearRefusal::Outdated,
        );

        $this->reopenYear($this->year->id);
        $this->closeYear($this->year->id);
        $this->approveYear($this->year->id);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'approved', 'outdated_since' => null]);
    }

    public function test_another_concept_changes_no_figure_of_a_closed_year(): void
    {
        $this->paid(on: '2025-12-30');
        $this->announce(PaymentNotice::Recorded);
        $this->closed($this->year);
        $this->paid(on: '2025-12-30', concept: 'Cuota de 2025');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame('Cuota de 2025', $this->entered()[0][3]);
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'outdated_since' => null]);

        $this->annulAtItsSource();
        $this->assertDatabaseMissing('treasury_fiscal_years', ['id' => $this->year->id, 'outdated_since' => null]);
    }

    public function test_one_of_an_approved_year_goes_to_the_first_day_of_the_oldest_open_one(): void
    {
        $this->approved($this->year);
        $this->paid(on: '2025-12-30');
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame([['2026-01-01', 3_000, 'Banco', 'Cuota 2026']], $this->entered());
        $this->assertSame('Cobrado el 30/12/2025, en un ejercicio ya aprobado.', $this->theEntry()->notes);

        // It stays there while its own day is the same
        $this->paid(2_000, '2025-12-30');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame([['2026-01-01', 2_000, 'Banco', 'Cuota 2026']], $this->entered());
    }

    /**
     * Moved here from an approved year, it has no other place to go: it is not looked for again
     */
    #[DataProvider('changesOfTheSameDay')]
    public function test_one_moved_to_a_year_closed_since_stays_in_it(int $cents, string $concept, bool $isOutdated): void
    {
        $this->approved($this->year);
        $this->paid(on: '2025-12-30');
        $this->announce(PaymentNotice::Recorded);
        $entry = $this->theEntry();
        $this->editEntry($entry->id, $this->entryData(accountId: $this->accounts['cash'], categoryId: $this->usual('Donaciones'), notes: 'En mano'));
        $second = $this->secondYear();
        $this->closed($second);

        $this->paid($cents, '2025-12-30', concept: $concept);
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([['2026-01-01', $cents, 'Caja', $concept]], $this->entered());
        $after = $this->theEntry();
        $this->assertSame([$entry->id, 'Donaciones', 'En mano'], [$after->id, $after->category?->name, $after->notes]);
        $this->assertSame($isOutdated, $second->id === TreasuryFiscalYearModel::query()->whereNotNull('outdated_since')->value('id'));
    }

    /**
     * @return array<string, array{int, string, bool}>
     */
    public static function changesOfTheSameDay(): array
    {
        return [
            'another amount' => [2_500, 'Cuota 2026', true],
            'another concept alone' => [3_000, 'Cuota 2025', false],
        ];
    }

    public function test_it_leaves_the_ledger_when_it_goes_past_what_an_entry_may_be(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->paid(100_000_000);
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([], $this->entered());
        $this->assertSame('cap', $this->payment()?->waits_for);
    }

    public function test_the_note_of_the_day_follows_it_and_one_by_hand_does_not(): void
    {
        $this->approved($this->year);
        $this->paid(on: '2025-12-30');
        $this->announce(PaymentNotice::Recorded);
        $this->paid(on: '2025-11-05');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('Cobrado el 05/11/2025, en un ejercicio ya aprobado.', $this->theEntry()->notes);

        $this->paid(on: '2026-02-01');
        $this->announce(PaymentNotice::Changed);
        $this->assertNull($this->theEntry()->notes);
        $this->assertSame('2026-02-01', $this->entered()[0][0]);

        $this->editEntry($this->theEntry()->id, $this->entryData(accountId: $this->accounts['bank'], categoryId: $this->usual('Donaciones'), notes: 'En mano'));
        $this->paid(on: '2025-11-05');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('En mano', $this->theEntry()->notes);
    }

    public function test_one_said_again_keeps_following_its_method_whatever_the_settings_say_since(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $this->anAccount('Banco nuevo')->id, 'cash' => $this->accounts['cash']], $this->accounts['unclassified']));
        $this->paid(2_500, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('Banco', $this->theEntry()->account->name);

        // Nobody chose that account by hand, so another method still moves it
        $this->paid(2_500, '2025-05-01', PaymentMethod::Cash);
        $this->announce(PaymentNotice::Changed);
        $this->assertSame('Caja', $this->theEntry()->account->name);
    }

    public function test_a_change_that_waits_is_told_once_and_does_not_outlive_its_source(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->closed($this->secondYear());
        $this->paid(2_500, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->announce(PaymentNotice::Changed);
        // What the ledger says of it, and what it will say
        $this->assertSame(['waiting', 'change', 3_000, 2_500], $this->waiting());

        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(['entered', null, 3_000, null], $this->waiting());
        app(PaymentFollowerInterface::class)->keep((string) $this->payment()?->id, null);

        $this->assertSame(['entered', null], [$this->payment()?->state, $this->payment()?->waits_for]);
        $this->assertSame([['2025-05-01', 3_000, 'Banco', 'Cuota 2026']], $this->entered());
        $this->assertSame(
            [['entered', []], ['change_waits', ['source_amount: 3000 → 2500']], ['source_lost', []], ['kept', []]],
            array_map(static fn (array $change): array => [$change[0], $change[2]], $this->history(ChangeSubject::Entry, $this->theEntry()->id)),
        );
    }

    public function test_a_change_that_waits_says_the_last_amount_and_none_once_it_is_entered_or_annulled(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $second = $this->secondYear();
        $this->closeYear($second->id);
        $this->paid(2_500, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->paid(2_800, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(['waiting', 'change', 3_000, 2_800], $this->waiting());

        $this->annulAtItsSource();
        $this->assertSame(['waiting', 'annulment', 3_000, null], $this->waiting());

        // Its source has it again, with another amount
        $this->paid(2_800, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(['waiting', 'change', 3_000, 2_800], $this->waiting());

        $this->reopenYear($second->id);
        $this->assertSame(['entered', null, 2_800, null], $this->waiting());
    }

    public function test_another_amount_in_an_approved_year_is_undone_and_said_again(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $activity = $this->anActivity();
        $this->editEntry($this->theEntry()->id, $this->entryData(accountId: $this->accounts['cash'], categoryId: $this->usual('Donaciones'), activityId: $activity->id));
        $this->approved($this->year);
        $this->paid(2_500, '2025-05-01');
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([
            ['2025-05-01', 3_000, 'Caja', 'Cuota 2026'],
            ['2026-01-01', -3_000, 'Caja', 'Contraasiento de: Cuota 2026'],
            ['2026-01-01', 2_500, 'Caja', 'Cuota 2026'],
        ], $this->entered());
        $this->assertSame(['Donaciones', $activity->id], [$this->theEntry()->category?->name, $this->theEntry()->activity_id]);

        // The new one follows its source in the open year
        $this->paid(2_600, '2025-05-01');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(2_600, $this->theEntry()->effect_cents);
        $this->assertCount(3, $this->entered());
    }

    public function test_another_method_in_an_approved_year_moves_the_money_in_the_open_one(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->paid(on: '2025-05-01', method: PaymentMethod::Cash);
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([['Banco', -3_000], ['Caja', 3_000]], array_map(static fn (array $entry): array => [$entry[2], $entry[1]], array_slice($this->entered(), 1)));
    }

    public function test_another_day_or_concept_in_an_approved_year_only_tells_the_history(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->paid(on: '2026-02-01', concept: 'Cuota de 2025');
        $this->announce(PaymentNotice::Changed);
        $this->announce(PaymentNotice::Changed);

        $this->assertSame([['2025-05-01', 3_000, 'Banco', 'Cuota 2026']], $this->entered());
        $this->assertSame(
            [['followed', null, ['source_paid_on: 2025-05-01 → 2026-02-01', 'source_concept: Cuota 2026 → Cuota de 2025']]],
            array_slice($this->history(ChangeSubject::Entry, $this->theEntry()->id), 1),
        );
    }

    public function test_one_annulled_in_an_approved_year_is_undone_once_some_year_takes_it(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        app(FiscalYearServiceInterface::class);
        $second = $this->secondYear();
        $this->closeYear($second->id);

        $this->annulAtItsSource();
        $this->assertCount(1, $this->entered());
        $this->assertSame(['waiting', 'annulment', 3_000, null], $this->waiting());

        $this->reopenYear($second->id);
        $this->assertSame([
            ['2025-05-01', 3_000, 'Banco', 'Cuota 2026'],
            ['2026-01-01', -3_000, 'Banco', 'Contraasiento de: Cuota 2026'],
        ], $this->entered());
        $this->assertSame('annulled', $this->payment()?->state);
        $this->assertDatabaseCount('treasury_payment_notices', 0);
    }

    /**
     * How it is, what it waits for, the amount the ledger follows and the one that waits
     *
     * @return array{string|null, string|null, int|null, int|null}
     */
    private function waiting(): array
    {
        $payment = $this->payment();

        return [$payment?->state, $payment?->waits_for, $payment?->amount_cents, $payment?->waiting_cents];
    }

    private function secondYear(): FiscalYear
    {
        return app(FiscalYearRepositoryInterface::class)->last() ?? $this->year;
    }

    #[DataProvider('waits')]
    public function test_it_waits_for_what_it_lacks(int $cents, string $on, string $reason): void
    {
        $this->paid($cents, $on);
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame([], $this->entered());
        $this->assertSame(['waiting', $reason], [$this->payment()?->state, $this->payment()?->waits_for]);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function waits(): array
    {
        return [
            'on a day to come' => [3_000, '2026-06-16', 'day'],
            'past what an entry may be' => [100_000_000, '2026-03-10', 'cap'],
        ];
    }

    public function test_it_waits_for_its_year_and_is_entered_once_it_is_opened(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->paid(on: '2027-01-10');
        $this->announce(PaymentNotice::Recorded);
        $this->assertSame('fiscal_year', $this->payment()?->waits_for);

        app(FiscalYearServiceInterface::class)->openNext(null);

        $this->assertSame([['2027-01-10', 3_000, 'Banco', 'Cuota 2026']], $this->entered());
        $this->assertSame(['entered', null], [$this->payment()?->state, $this->payment()?->waits_for]);
    }

    public function test_one_waiting_is_entered_although_its_source_has_lost_it_since(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->paid(on: '2027-01-10');
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);

        app(FiscalYearServiceInterface::class)->openNext(null);

        $this->assertCount(1, $this->entered());
        $this->assertNotNull($this->payment()?->unavailable_since);
    }

    public function test_it_waits_for_an_account_until_the_settings_give_one(): void
    {
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], null));
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->assertSame('account', $this->payment()?->waits_for);

        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $this->accounts['bank']], null));
        $this->assertCount(1, $this->entered());
    }

    public function test_what_was_paid_before_the_first_year_is_in_the_opening(): void
    {
        $this->paid(on: '2024-12-31');
        $this->announce(PaymentNotice::Recorded);
        $this->assertSame([], $this->entered());
        $this->assertSame('before_start', $this->payment()?->state);

        $this->paid(on: '2025-01-01');
        $this->announce(PaymentNotice::Changed);
        $id = $this->theEntry()->id;
        $this->paid(on: '2024-12-31');
        $this->announce(PaymentNotice::Changed);
        $this->assertSame([], $this->entered());
        $this->assertSame('taken_out', $this->lastChange($id)[0]);
    }

    public function test_the_category_of_the_fees_is_created_when_it_is_missing(): void
    {
        TreasuryCategoryModel::query()->delete();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        $this->assertSame(ReservedCategory::MembershipFees->value, $this->theEntry()->category?->reserved);
    }

    public function test_one_its_source_lost_is_kept_and_not_marked_again(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $follower = app(PaymentFollowerInterface::class);

        $follower->keep((string) $this->payment()?->id, null);
        $this->announce(PaymentNotice::Changed);

        $this->assertCount(1, $this->entered());
        $this->assertNull($this->payment()?->unavailable_since);
        $this->assertSame(['entered', 'source_lost', 'kept'], array_column($this->history(ChangeSubject::Entry, $this->theEntry()->id), 0));
        $this->assertRefused(PaymentRefusal::NotUnavailable, fn () => $follower->annul((string) $this->payment()?->id, null));
    }

    public function test_one_its_source_lost_is_annulled_by_hand_after_asking_again(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $id = $this->theEntry()->id;
        $annul = fn () => app(PaymentFollowerInterface::class)->annul((string) $this->payment()?->id, null);

        InMemoryPaymentSource::breakDown();
        $this->assertRefused(PaymentRefusal::SourceUnreadable, $annul);
        InMemoryPaymentSource::repair();

        $this->paid(2_000);
        $this->assertRefused(PaymentRefusal::StillPaid, $annul);
        $this->assertSame(2_000, $this->theEntry()->effect_cents);

        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $annul();
        $this->assertSame([], $this->entered());
        $this->assertSame('annulled_by_hand', $this->lastChange($id)[0]);
    }

    public function test_one_of_a_source_nobody_follows_is_not_even_written_down(): void
    {
        event(new PaymentAnnounced('memberships.other', self::FEE, PaymentNotice::Recorded));

        $this->assertDatabaseCount('treasury_payment_notices', 0);
        $this->assertDatabaseCount('treasury_payments', 0);
    }

    public function test_the_last_year_goes_with_its_automatic_entries_which_wait_again(): void
    {
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $years = app(FiscalYearServiceInterface::class);
        $second = $this->secondYear();
        $this->assertNull($years->deletionRefusal($second->id));
        app(VoucherServiceInterface::class)->save($this->theEntry()->id, new VoucherList([new Voucher(null, 'https://example.org/recibo')]), (new VoucherList)->fingerprint(), null);

        $years->delete($second->id, null);
        $this->assertSame([], $this->entered());
        $this->assertSame('fiscal_year', $this->payment()?->waits_for);

        $years->openNext(null);
        $this->assertCount(1, $this->entered());
        $this->assertCount(1, app(VoucherServiceInterface::class)->of($this->theEntry()->id)->vouchers);
        $this->anEntry(on: '2026-02-01', accountId: $this->accounts['bank']);
        $this->assertSame(FiscalYearRefusal::HasEntries, $years->deletionRefusal($this->secondYear()->id));
    }

    public function test_a_year_with_an_automatic_reversal_is_not_deleted(): void
    {
        $this->paid(on: '2025-05-01');
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->annulAtItsSource();

        $this->assertCount(2, $this->entered());
        $this->assertSame(FiscalYearRefusal::HasEntries, app(FiscalYearServiceInterface::class)->deletionRefusal($this->secondYear()->id));
    }

    public function test_who_paid_is_neither_queued_nor_noted(): void
    {
        Queue::fake();
        $this->paid(payer: 'Ana Pérez');
        $this->announce(PaymentNotice::Recorded);
        app(PaymentSourcesInterface::class)->passAll();

        $this->assertDatabaseCount('treasury_payment_notices', 1);
        $this->assertStringNotContainsString('Ana', (string) DB::table('treasury_payment_notices')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $jobs = [...Queue::pushed(SettlePaymentJob::class), ...Queue::pushed(PassPaymentsJob::class)];
        $this->assertCount(2, $jobs);
        $this->assertStringNotContainsString('Ana', serialize($jobs));
    }

    public function test_who_paid_is_written_nowhere(): void
    {
        $this->approved($this->year);
        $this->paid(on: '2025-12-30', payer: 'Ana Pérez');
        $this->announce(PaymentNotice::Recorded);
        $this->paid(on: '2026-01-10', payer: 'Ana Pérez');
        $this->announce(PaymentNotice::Changed);
        $this->annulAtItsSource();

        foreach (['treasury_payments', 'treasury_entries', 'treasury_changes', 'treasury_payment_sources'] as $table) {
            $this->assertStringNotContainsString('Ana', (string) DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(0, TreasuryEntryModel::query()->count());
    }

    /**
     * @return array{string, string|null, list<string>}
     */
    private function lastChange(string $entryId): array
    {
        return array_last($this->history(ChangeSubject::Entry, $entryId)) ?? ['', null, []];
    }

    private function assertRefused(PaymentRefusal $reason, \Closure $ask): void
    {
        $this->assertThrows($ask, static fn (Throwable $e): bool => $e instanceof PaymentRefusedException && $e->reason === $reason);
    }

    /**
     * One in the ledger, with a file and a link
     *
     * @return array{string, VoucherFile} its entry and its file
     */
    private function withAFile(string $on = '2026-03-10'): array
    {
        $this->paid(on: $on);
        $this->announce(PaymentNotice::Recorded);
        $id = $this->theEntry()->id;
        $file = $this->aFile();
        app(VoucherServiceInterface::class)->save($id, new VoucherList([new Voucher(null, null, file: $file), new Voucher(null, 'https://example.org/recibo')]), (new VoucherList)->fingerprint(), null);

        return [$id, $file];
    }
}
