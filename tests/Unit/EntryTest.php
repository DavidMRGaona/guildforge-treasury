<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function effects(): array
    {
        $equity = static fn (EquityMovement $movement): array => ['kind' => EntryKind::Equity, 'movement' => $movement];

        return [
            'income' => [['kind' => EntryKind::Income], 1_050],
            'an expense' => [[], -1_050],
            'a transfer, for the account it comes from' => [['kind' => EntryKind::Transfer, 'toAccountId' => 'cash', 'categoryId' => null], -1_050],
            'a loan received' => [$equity(EquityMovement::LoanReceived), 1_050],
            'a loan repaid' => [$equity(EquityMovement::LoanRepaid), -1_050],
            'a deposit given' => [$equity(EquityMovement::DepositGiven), -1_050],
            'a deposit recovered' => [$equity(EquityMovement::DepositRecovered), 1_050],
            'money of others collected' => [$equity(EquityMovement::ThirdPartyCollected), 1_050],
            'money of others handed over' => [$equity(EquityMovement::ThirdPartyHandedOver), -1_050],
            'a reversed expense' => [['reversesEntryId' => 'other', 'notes' => 'Error'], 1_050],
            'reversed income' => [['kind' => EntryKind::Income, 'reversesEntryId' => 'other', 'notes' => 'Error'], -1_050],
            'a reversed loan' => [[...$equity(EquityMovement::LoanReceived), 'reversesEntryId' => 'other', 'notes' => 'Error'], -1_050],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('effects')]
    public function test_what_it_does_to_its_account(array $data, int $cents): void
    {
        $this->assertSame($cents, $this->entry($data)->effect()->cents);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function impossible(): array
    {
        return [
            'nothing' => [['amount' => Money::zero()]],
            'below zero' => [['amount' => Money::fromCents(-1)]],
            'past the cap' => [['amount' => Money::fromCents(Entry::MAX_CENTS + 1)]],
            'a transfer to nowhere' => [['kind' => EntryKind::Transfer, 'categoryId' => null]],
            'a transfer to the same account' => [['kind' => EntryKind::Transfer, 'categoryId' => null, 'toAccountId' => 'bank']],
            'a transfer with a category' => [['kind' => EntryKind::Transfer, 'toAccountId' => 'cash']],
            'an expense to another account' => [['toAccountId' => 'cash']],
            'an expense with no category' => [['categoryId' => null]],
            'equity with no movement' => [['kind' => EntryKind::Equity]],
            'an expense with a movement' => [['movement' => EquityMovement::LoanRepaid]],
            'no concept' => [['concept' => "\u{00A0} "]],
            'a long concept' => [['concept' => str_repeat('ñ', 201)]],
            'a long counterparty' => [['counterparty' => str_repeat('ñ', 151)]],
            'long notes' => [['notes' => str_repeat('ñ', 1001)]],
            'a transfer for an activity' => [['kind' => EntryKind::Transfer, 'categoryId' => null, 'toAccountId' => 'cash', 'activityId' => 'conference']],
            'a loan for an activity' => [['kind' => EntryKind::Equity, 'movement' => EquityMovement::LoanRepaid, 'activityId' => 'conference']],
            'more shared among grants than there is' => [['grants' => self::shares(GrantShareKind::Spent, 1_051)]],
            'an expense received from a grant' => [['grants' => self::shares(GrantShareKind::Received, 1_000)]],
            'income spent on a grant' => [['kind' => EntryKind::Income, 'grants' => self::shares(GrantShareKind::Spent, 1_000)]],
            'a transfer of a grant' => [['kind' => EntryKind::Transfer, 'categoryId' => null, 'toAccountId' => 'cash', 'grants' => self::shares(GrantShareKind::Spent, 1_000)]],
            'a payment of another module of a grant' => [['kind' => EntryKind::Income, 'paymentId' => 'payment', 'grants' => self::shares(GrantShareKind::Received, 1_000)]],
            'a reversal that does not say why' => [['reversesEntryId' => 'other', 'notes' => ' ']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('impossible')]
    public function test_what_makes_no_sense_is_no_entry(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->entry($data);
    }

    public function test_texts_are_trimmed_and_the_cap_is_taken(): void
    {
        $entry = $this->entry(['concept' => ' Luz ', 'counterparty' => ' ', 'notes' => '', 'amount' => Money::fromCents(Entry::MAX_CENTS)]);

        $this->assertSame(['Luz', null, null], [$entry->concept, $entry->counterparty, $entry->notes]);
        $this->assertSame('999999,99', $entry->amount->format(',', ''));
    }

    public function test_what_changes_is_said_with_the_names_of_then(): void
    {
        $names = ['bank' => 'Banco', 'cash' => 'Caja', 'rent' => 'Alquiler'];
        $before = $this->entry();
        $after = $this->entry(['accountId' => 'cash', 'amount' => Money::fromCents(20), 'notes' => 'Con recibo']);

        $said = static fn (array $changes): array => array_map(static fn (FieldChange $change): array => [$change->field, $change->from, $change->to], $changes);
        $this->assertSame([['account', 'Banco', 'Caja'], ['amount', '1050', '20'], ['notes', null, 'Con recibo']], $said($before->changesTo($after, $names)));
        $this->assertSame([], $before->changesTo($this->entry(), $names));
        $this->assertSame(
            [['kind', 'expense', null], ['occurred_on', '2026-03-02', null], ['account', 'Banco', null], ['amount', '1050', null], ['category', 'Alquiler', null], ['concept', 'Local', null]],
            $said($before->changesTo(null, $names)),
        );
        $this->assertNotSame($before->fingerprint(), $after->fingerprint());

        $assigned = $this->entry(['activityId' => 'conference']);
        $this->assertSame([['activity', null, 'Jornadas']], $said($before->changesTo($assigned, [...$names, 'conference' => 'Jornadas'])));
        $this->assertNotSame($before->fingerprint(), $assigned->fingerprint());
        $this->assertSame($before->fingerprint(), $this->entry()->fingerprint());

        $shared = $this->entry(['grants' => self::shares(GrantShareKind::Spent, 1_050)]);
        $this->assertSame([['grant_spent', null, '1050']], $said($before->changesTo($shared, [...$names, 'grant' => 'Ayuntamiento'])));
        $this->assertContains(['grant_spent', '1050', null], $said($shared->changesTo(null, $names)));
        $this->assertNotSame($before->fingerprint(), $shared->fingerprint());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<GrantShareKind>  $kinds
     */
    #[DataProvider('shareable')]
    public function test_what_it_may_be_for_a_grant(array $data, array $kinds): void
    {
        $this->assertSame($kinds, $this->entry($data)->shareKinds());
    }

    /**
     * @return array<string, array{array<string, mixed>, list<GrantShareKind>}>
     */
    public static function shareable(): array
    {
        return [
            'income' => [['kind' => EntryKind::Income], [GrantShareKind::Received]],
            'an expense' => [[], [GrantShareKind::Spent, GrantShareKind::Repaid]],
            'a transfer' => [['kind' => EntryKind::Transfer, 'toAccountId' => 'cash', 'categoryId' => null], []],
            'a loan' => [['kind' => EntryKind::Equity, 'movement' => EquityMovement::LoanReceived], []],
            'a payment of another module' => [['kind' => EntryKind::Income, 'paymentId' => 'payment'], []],
        ];
    }

    /**
     * With a payment lost on the way, it would be entered again
     */
    public function test_shared_otherwise_it_is_the_same_one(): void
    {
        $entry = $this->entry(['kind' => EntryKind::Income, 'counterparty' => 'Ayuntamiento', 'notes' => 'Nota', 'createdBy' => 'someone', 'activityId' => 'conference', 'paymentId' => 'payment', 'reversesEntryId' => 'other']);

        $this->assertEquals($entry, $entry->sharedAs(new GrantShareList));
    }

    private static function shares(GrantShareKind $kind, int $cents): GrantShareList
    {
        return new GrantShareList([new GrantShare('grant', $kind, Money::fromCents($cents))]);
    }

    /**
     * An expense of 10,50 € unless told otherwise
     *
     * @param  array<string, mixed>  $data
     */
    private function entry(array $data = []): Entry
    {
        return new Entry(...[...[
            'id' => 'entry', 'fiscalYearId' => 'year', 'kind' => EntryKind::Expense, 'occurredOn' => new DateTimeImmutable('2026-03-02'),
            'accountId' => 'bank', 'amount' => Money::fromCents(1_050), 'concept' => 'Local', 'categoryId' => 'rent',
        ], ...$data]);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, int}> what it settles, with the sign of its effect, and what counts
     */
    public static function settled(): array
    {
        $income = ['kind' => EntryKind::Income];

        return [
            'nothing' => [[], 0, -1_050],
            'the whole of what was owed to it' => [[...$income, 'settles' => self::settles(1_050)], 1_050, 0],
            'less than what it was paid' => [[...$income, 'settles' => self::settles(1_000)], 1_000, 50],
            'more than what it was paid' => [[...$income, 'settles' => self::settles(1_200)], 1_200, -150],
            'something it owed' => [['settles' => self::settles(1_050)], -1_050, 0],
            'something it owed, paid with more' => [['settles' => self::settles(1_000)], -1_000, -50],
            'undone' => [['settles' => self::settles(1_000), 'reversesEntryId' => 'other', 'notes' => 'Error'], 1_000, 50],
            'a transfer, which never counts' => [['kind' => EntryKind::Transfer, 'toAccountId' => 'cash', 'categoryId' => null], 0, 0],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('settled')]
    public function test_what_settles_something_pending_does_not_count_again(array $data, int $settled, int $counted): void
    {
        $entry = $this->entry($data);

        $this->assertSame([$settled, $counted], [$entry->settled()->cents, $entry->counted()->cents]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function impossibleToSettle(): array
    {
        return [
            'with a transfer' => [['kind' => EntryKind::Transfer, 'toAccountId' => 'cash', 'categoryId' => null, 'settles' => self::settles(100)]],
            'with a loan' => [['kind' => EntryKind::Equity, 'movement' => EquityMovement::LoanRepaid, 'settles' => self::settles(100)]],
            'with what is received of a grant' => [['kind' => EntryKind::Income, 'settles' => self::settles(100), 'grants' => self::shares(GrantShareKind::Received, 100)]],
            'with what is given back of several grants' => [['settles' => self::settles(100), 'grants' => new GrantShareList([new GrantShare('one', GrantShareKind::Repaid, Money::fromCents(50)), new GrantShare('other', GrantShareKind::Repaid, Money::fromCents(50))])]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('impossibleToSettle')]
    public function test_only_income_and_expenses_settle_something_pending(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->entry($data);
    }

    public function test_what_is_paid_for_a_grant_may_settle_something_pending(): void
    {
        $entry = $this->entry(['settles' => self::settles(1_050), 'grants' => self::shares(GrantShareKind::Spent, 1_050)]);

        $this->assertSame(1_050, $entry->sharedAs($entry->grants)->settles?->amount->cents);
    }

    public function test_what_is_given_back_of_a_grant_may_settle_something_pending_and_its_interest_does_not(): void
    {
        $entry = $this->entry(['settles' => self::settles(1_000), 'grants' => self::shares(GrantShareKind::Repaid, 1_000)]);

        $this->assertSame([1_000, false], [Entry::amountThatSettles($entry->amount, $entry->grants)->cents, $entry->settlesForLess()]);
        $this->assertTrue($entry->settling(self::settles(1_001))->settlesForLess());
    }

    public function test_what_it_settles_is_part_of_what_was_read_and_of_what_is_told(): void
    {
        $before = $this->entry(['settles' => self::settles(1_000)]);
        $after = $this->entry(['settles' => self::settles(1_050)]);

        $this->assertNotSame($before->fingerprint(), $after->fingerprint());
        $this->assertNotSame($before->fingerprint(), $this->entry()->fingerprint());
        $this->assertEquals([new FieldChange('settled_amount', '1000', '1050')], $before->changesTo($after, ['pending' => 'Luz']));
        $this->assertEquals(
            [new FieldChange('settles_pending', 'Luz', null), new FieldChange('settled_amount', '1000', null)],
            $before->changesTo($this->entry(), ['pending' => 'Luz']),
        );
    }

    private static function settles(int $cents): SettledPending
    {
        return new SettledPending('pending', Money::fromCents($cents));
    }
}
