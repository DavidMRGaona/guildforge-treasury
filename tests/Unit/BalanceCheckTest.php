<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

final class BalanceCheckTest extends TestCase
{
    public function test_the_difference_is_what_there_is_over_what_the_ledger_says(): void
    {
        $this->assertSame(-350, $this->check(real: 48_000, book: 48_350)->difference()->cents);
        $this->assertSame(2_000, $this->check(real: -1_000, book: -3_000)->difference()->cents);
        $this->assertSame(0, $this->check(real: 5, book: 5)->difference()->cents);
    }

    public function test_the_note_is_kept_trimmed_or_not_at_all(): void
    {
        $this->assertSame('Contado entre dos', $this->check(note: "  Contado entre dos\n")->note);
        $this->assertNull($this->check(note: "\u{00A0} ")->note);
        $this->assertNull($this->check()->note);
    }

    public function test_a_note_too_long_is_refused(): void
    {
        $this->assertSame(BalanceCheck::NOTE_MAX_LENGTH, mb_strlen((string) $this->check(note: str_repeat('ñ', BalanceCheck::NOTE_MAX_LENGTH))->note));
        $this->expectException(InvalidArgumentException::class);

        $this->check(note: str_repeat('ñ', BalanceCheck::NOTE_MAX_LENGTH + 1));
    }

    public function test_a_balance_past_what_may_be_written_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->check(real: Money::MAX_CENTS + 1);
    }

    public function test_what_it_said_is_what_its_deletion_tells(): void
    {
        $told = static fn (BalanceCheck $check): array => array_map(static fn (FieldChange $change): array => [$change->field, $change->from, $change->to], $check->toldOnDeletion('Caja'));

        $this->assertSame([
            ['account', 'Caja', null],
            ['checked_on', '2026-03-01', null],
            ['real_balance', '100', null],
            ['book_balance', '250', null],
            ['check_note', 'Falta un tique', null],
            ['checked_by', 'ana', null],
            ['checked_at', '2026-03-02T09:30:00+00:00', null],
        ], $told($this->check(100, 250, 'Falta un tique', 'ana', '2026-03-02 09:30:00')));
        // Without a note, nor who made it when that account is not there any more
        $this->assertCount(4, $told($this->check()));
    }

    private function check(int $real = 0, int $book = 0, ?string $note = null, ?string $by = null, ?string $at = null): BalanceCheck
    {
        return new BalanceCheck('check', 'account', 'year', new DateTimeImmutable('2026-03-01'), Money::fromCents($real), Money::fromCents($book), $note, $by, $at === null ? null : new DateTimeImmutable($at.' UTC'));
    }
}
