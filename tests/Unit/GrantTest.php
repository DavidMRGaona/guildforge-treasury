<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrantTest extends TestCase
{
    public function test_it_is_called_by_who_gives_it_and_its_call(): void
    {
        $grant = new Grant('g', ' Ayuntamiento ', ' 2026/14 ', 'a', GrantStatus::Requested, purpose: '  ', notes: ' Nota ');

        $this->assertSame(['Ayuntamiento · 2026/14', null, 'Nota'], [$grant->label(), $grant->purpose, $grant->notes]);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('impossible')]
    public function test_what_makes_no_sense_is_not_a_grant(array $change): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Grant(...[...$this->granted(), ...$change]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function impossible(): array
    {
        return [
            'nobody gives it' => [['granter' => ' ']],
            'no call' => [['reference' => '']],
            'too long a call' => [['reference' => str_repeat('a', Grant::REFERENCE_MAX_LENGTH + 1)]],
            'too long a report' => [['report' => str_repeat('a', Grant::REPORT_MAX_LENGTH + 1)]],
            'granted without an amount' => [['granted' => null]],
            'granted for nothing' => [['granted' => Money::zero()]],
            'granted without a day' => [['grantedOn' => null]],
            'justified without an amount' => [['status' => GrantStatus::Justified, 'granted' => null]],
            'asked for nothing' => [['requested' => Money::zero()]],
            'something before of one nobody granted' => [['status' => GrantStatus::Requested, 'before' => new GrantBefore(Money::fromCents(1))]],
            'it ends before it starts' => [['runsFrom' => new DateTimeImmutable('2026-05-02'), 'runsUntil' => new DateTimeImmutable('2026-05-01')]],
        ];
    }

    public function test_only_while_it_waits_or_is_refused_it_needs_no_amount(): void
    {
        foreach ([GrantStatus::Requested, GrantStatus::Rejected] as $status) {
            $this->assertNotInstanceOf(Money::class, (new Grant(...[...$this->granted(), 'status' => $status, 'granted' => null, 'grantedOn' => null]))->granted);
        }
    }

    /**
     * @param  list<GrantShareKind>  $kinds
     */
    #[DataProvider('statuses')]
    public function test_what_it_takes_depends_on_its_status(GrantStatus $status, array $kinds): void
    {
        $this->assertSame($kinds, array_values(array_filter(GrantShareKind::cases(), $status->takes(...))));
    }

    /**
     * @return array<string, array{GrantStatus, list<GrantShareKind>}>
     */
    public static function statuses(): array
    {
        return [
            'requested' => [GrantStatus::Requested, []],
            'granted' => [GrantStatus::Granted, GrantShareKind::cases()],
            'justified' => [GrantStatus::Justified, [GrantShareKind::Received, GrantShareKind::Repaid]],
            'closed' => [GrantStatus::Closed, []],
            'rejected' => [GrantStatus::Rejected, []],
        ];
    }

    public function test_any_change_is_told_and_seen(): void
    {
        $before = new Grant(...$this->granted());
        $after = new Grant(...[
            ...$this->granted(), 'granter' => 'Diputación', 'activityId' => 'b', 'status' => GrantStatus::Justified, 'granted' => Money::fromCents(90_000),
            'justifyBy' => new DateTimeImmutable('2026-12-31'), 'report' => 'Se hizo', 'before' => new GrantBefore(Money::fromCents(500), pendingIds: ['p', 'o', 'p']),
        ]);

        $this->assertNotSame($before->fingerprint(), $after->fingerprint());
        $this->assertSame($before->fingerprint(), new Grant(...$this->granted())->fingerprint());
        $changes = [];
        foreach ($before->changesTo($after, ['a' => 'Jornadas', 'b' => 'Torneo', 'p' => 'Primer pago', 'o' => 'Otro pago']) as $change) {
            $changes[$change->field] = [$change->from, $change->to];
        }
        $this->assertSame([
            'granter' => ['Ayuntamiento', 'Diputación'],
            'activity' => ['Jornadas', 'Torneo'],
            'grant_status' => ['granted', 'justified'],
            'granted_amount' => ['100000', '90000'],
            'justify_by' => [null, '2026-12-31'],
            'report' => [null, 'Se hizo'],
            'received_before' => [null, '500'],
            'opening_pendings' => [null, 'Otro pago, Primer pago'],
        ], $changes);
    }

    /**
     * @return array<string, mixed>
     */
    private function granted(): array
    {
        return [
            'id' => 'g', 'granter' => 'Ayuntamiento', 'reference' => '2026/14', 'activityId' => 'a', 'status' => GrantStatus::Granted,
            'granted' => Money::fromCents(100_000), 'grantedOn' => new DateTimeImmutable('2026-02-01'),
        ];
    }
}
