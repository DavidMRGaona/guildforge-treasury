<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Statements;

use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Infrastructure\Statements\Norma43File;
use Modules\Treasury\Tests\Support\BuildsNorma43;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Norma43FileTest extends TestCase
{
    use BuildsNorma43;

    public function test_it_reads_an_account_with_its_movements_and_balances(): void
    {
        $file = Norma43File::read($this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260304', -1_250, 'LUZ']])));

        $this->assertCount(1, $file->accounts);
        $this->assertSame([], $file->notices);
        $account = $file->accounts[0];
        $this->assertTrue($account->isOf(Iban::fromString('ES91 2100 0418 4502 0005 1332')));
        $this->assertFalse($account->isOf(Iban::fromString('ES79 2100 0813 6101 2345 6789')));
        $this->assertSame('1332', $account->ending());
        $statement = $account->statement();
        $this->assertSame(['2026-03-01', '2026-03-31'], [$statement->from->format('Y-m-d'), $statement->to->format('Y-m-d')]);
        $this->assertSame([10_000, 11_750], [$statement->opening?->cents, $statement->closing?->cents]);
        $this->assertSame([
            ['2026-03-02', 3_000, 'CUOTA', 13_000],
            ['2026-03-04', -1_250, 'LUZ', 11_750],
        ], array_map(static fn (StatementMove $move): array => [$move->on->format('Y-m-d'), $move->amount->cents, $move->text, $move->balance?->cents], $statement->moves));
    }

    public function test_the_day_is_the_one_of_the_account_not_the_value_date(): void
    {
        $account = str_replace('260302260302', '260302260228', $this->norma43Account([['260302', 3_000]]));
        $move = Norma43File::read($this->norma43($account))->accounts[0]->statement()->moves[0];

        $this->assertSame(['2026-03-02', '2026-02-28'], [$move->on->format('Y-m-d'), $move->valueOn?->format('Y-m-d')]);
    }

    public function test_an_overdrawn_account_is_below_zero(): void
    {
        $statement = Norma43File::read($this->norma43($this->norma43Account([['260302', 1_000]], opening: -5_000)))->accounts[0]->statement();

        $this->assertSame([-5_000, -4_000], [$statement->opening?->cents, $statement->closing?->cents]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encodings(): iterable
    {
        yield 'of the standard' => ['CP850'];
        yield 'of Windows' => ['Windows-1252'];
        yield 'UTF-8' => ['UTF-8'];
    }

    #[DataProvider('encodings')]
    public function test_every_encoding_gives_the_same_text_in_its_place(string $encoding): void
    {
        $contents = $this->norma43($this->norma43Account([['260302', 3_000, 'ESPAÑA CAMIÓN PEQUEÑO'], ['260303', -100, 'ÑANDÚ']]));

        $moves = Norma43File::read(mb_convert_encoding($contents, $encoding, 'UTF-8'))->accounts[0]->statement()->moves;

        $this->assertSame(['ESPAÑA CAMIÓN PEQUEÑO', 'ÑANDÚ'], [$moves[0]->text, $moves[1]->text]);
    }

    public function test_a_long_text_is_put_together_from_its_records(): void
    {
        $text = 'TRANSFERENCIA DE UNA PERSONA CON UN NOMBRE LARGO QUE NO CABE EN EL PRIMER REGISTRO Y SIGUE';

        $this->assertSame($text, Norma43File::read($this->norma43($this->norma43Account([['260302', 3_000, $text]])))->accounts[0]->statement()->moves[0]->text);
    }

    public function test_a_movement_without_text_says_its_common_concept(): void
    {
        $contents = preg_replace('/23\d\d[^\r]*\r\n/', '', $this->norma43Account([['260302', 3_000]])) ?? '';

        $this->assertSame('GIROS - TRANSFERENCIAS - TRASPASOS - CHEQUES', Norma43File::read($this->norma43($contents))->accounts[0]->statement()->moves[0]->text);
    }

    public function test_what_adds_nothing_is_passed_over(): void
    {
        $account = $this->norma43Account([['260302', 3_000]]);
        $other = $this->record('2401'.'840'.str_pad('3300', 14, '0', STR_PAD_LEFT));
        $file = $this->record('00'.'2100'.'260331').str_replace($this->record('2301MOVIMIENTO'), $this->record('2301MOVIMIENTO').$other, $account);

        $this->assertCount(1, Norma43File::read($this->norma43($file)."\x1A")->accounts[0]->statement()->moves);
    }

    public function test_trailing_spaces_may_be_missing(): void
    {
        $contents = preg_replace('/ +\r\n/', "\n", $this->norma43($this->norma43Account([['260302', 3_000]]))) ?? '';

        $this->assertCount(1, Norma43File::read($contents)->accounts[0]->statement()->moves);
    }

    public function test_a_charge_of_nothing_is_counted_as_the_bank_does(): void
    {
        $account = $this->norma43Account([['260302', 3_000]], but: ['debits' => 1]);
        // Key 1, a debit, of zero euros
        $nothing = $this->record('22'.'    '.'0418'.'260302'.'260302'.'04'.'000'.'1'.str_repeat('0', 14).str_repeat('0', 22));
        $file = str_replace($this->record('2301MOVIMIENTO'), $this->record('2301MOVIMIENTO').$nothing, $account);

        $this->assertCount(2, Norma43File::read($this->norma43($file))->accounts[0]->statement()->moves);
    }

    public function test_records_with_no_breaks_may_end_with_one(): void
    {
        $contents = str_replace("\r\n", '', $this->norma43($this->norma43Account([['260302', 3_000]])));

        foreach (['', "\r\n", "\n\n", "\r\n\x1A"] as $end) {
            $this->assertCount(1, Norma43File::read($contents.$end)->accounts[0]->statement()->moves);
        }
    }

    public function test_a_value_day_of_zeros_is_none(): void
    {
        $contents = str_replace('0418'.'260302'.'260302', '0418'.'260302'.'000000', $this->norma43($this->norma43Account([['260302', 3_000]])));

        $this->assertNotInstanceOf(\DateTimeImmutable::class, Norma43File::read($contents)->accounts[0]->statement()->moves[0]->valueOn);
    }

    public function test_the_letter_two_encodings_share_is_told_by_those_beside_it(): void
    {
        foreach (["Caf\xE9 del local" => 'Café del local', "MEN\xE9 DEL LOCAL" => 'MENÚ DEL LOCAL'] as $written => $read) {
            $contents = str_replace('TEXTO DE PRUEBA', $written, $this->norma43($this->norma43Account([['260302', 3_000, 'TEXTO DE PRUEBA']])));
            $this->assertSame($read, Norma43File::read($contents)->accounts[0]->statement()->moves[0]->text);
        }
    }

    public function test_the_same_account_in_several_blocks_is_one(): void
    {
        $file = Norma43File::read($this->norma43(
            $this->norma43Account([['260302', 3_000]], 10_000, '260301', '260331'),
            $this->norma43Account([['260402', -500]], 13_000, '260401', '260430'),
        ));

        $this->assertCount(1, $file->accounts);
        $statement = $file->accounts[0]->statement();
        $this->assertSame(['2026-03-01', '2026-04-30', 10_000, 12_500], [$statement->from->format('Y-m-d'), $statement->to->format('Y-m-d'), $statement->opening?->cents, $statement->closing?->cents]);
        $this->assertCount(2, $statement->moves);
        $this->assertSame([], $statement->notices);
    }

    public function test_every_account_of_the_file_is_told_apart(): void
    {
        $file = Norma43File::read($this->norma43($this->norma43Account([]), $this->norma43Account([['260302', 100]], but: ['account' => '210008131234567890'])));

        $this->assertSame(['1332', '7890'], array_map(static fn ($account): string => $account->ending(), $file->accounts));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, StatementProblem}>
     */
    public static function brokenAccounts(): iterable
    {
        yield 'another number of charges' => [['debits' => 2], StatementProblem::Totals];
        yield 'another sum' => [['credited' => 3_001], StatementProblem::Totals];
        yield 'another final balance' => [['closing' => 1], StatementProblem::Totals];
        yield 'dollars' => [['currency' => '840'], StatementProblem::Currency];
    }

    /**
     * @param  array<string, mixed>  $but
     */
    #[DataProvider('brokenAccounts')]
    public function test_an_account_that_does_not_square_is_refused_and_the_others_are_not(array $but, StatementProblem $problem): void
    {
        $file = Norma43File::read($this->norma43($this->norma43Account([['260302', 3_000]], but: $but), $this->norma43Account([], but: ['account' => '210008131234567890'])));

        $this->assertSame(0, $file->accounts[1]->statement()->opening?->minus($file->accounts[1]->statement()->closing ?? throw new \LogicException)->cents);
        $this->assertProblem($problem, static fn () => $file->accounts[0]->statement());
    }

    /**
     * @return iterable<string, array{string, StatementProblem, int|null}>
     */
    public static function brokenFiles(): iterable
    {
        $pad = static fn (string $text): string => str_pad($text, 80)."\r\n";
        $header = $pad('11'.self::BANK_ACCOUNT.'260301'.'260331'.'2'.'00000000010000'.'978'.'3');

        yield 'a record nobody knows' => [$header.$pad('77'), StatementProblem::Record, 2];
        yield 'a movement of no account' => [$pad('22'), StatementProblem::Record, 1];
        yield 'a day that does not exist' => [$header.$pad('22    0418'.'260231'.'260231'.'04000'.'2'.'00000000003000'), StatementProblem::Record, 2];
        yield 'an amount that is not one' => [$header.$pad('22    0418'.'260201'.'260201'.'04000'.'2'.'0000000000 000'), StatementProblem::Record, 2];
        yield 'no end of the account' => [$header, StatementProblem::Cut, null];
        yield 'nothing' => ["\r\n", StatementProblem::Empty, null];
    }

    #[DataProvider('brokenFiles')]
    public function test_a_broken_file_says_where(string $contents, StatementProblem $problem, ?int $row): void
    {
        $exception = $this->assertProblem($problem, static fn () => Norma43File::read($contents));

        $this->assertSame($row, $exception->row);
    }

    public function test_the_count_of_records_only_warns_and_may_include_itself(): void
    {
        $account = $this->norma43Account([['260302', 3_000]]);
        $end = fn (int $count): string => $this->record('88'.str_repeat('9', 18).sprintf('%06d', $count));
        $records = substr_count($account, "\r\n");

        $this->assertSame([], Norma43File::read($account.$end($records))->notices);
        $this->assertSame([], Norma43File::read($account.$end($records + 1))->notices);
        $this->assertSame([StatementNotice::RecordCount], Norma43File::read($account.$end($records + 2))->notices);
        $this->assertSame([StatementNotice::RecordCount], Norma43File::read($account)->notices);
    }

    public function test_it_is_told_from_a_sheet_by_its_first_record(): void
    {
        $contents = $this->norma43($this->norma43Account([]));

        $this->assertTrue(Norma43File::isOne($contents));
        $this->assertTrue(Norma43File::isOne("\r\n".$this->record('00'.'2100'.'260331').$contents));
        $this->assertFalse(Norma43File::isOne("11/03/2026;Cuota;30,00\r\n"));
        $this->assertFalse(Norma43File::isOne('PK'."\x03\x04"));
    }

    /**
     * @param  callable(): mixed  $read
     */
    private function assertProblem(StatementProblem $problem, callable $read): StatementUnreadableException
    {
        try {
            $read();
        } catch (StatementUnreadableException $exception) {
            $this->assertSame($problem, $exception->problem);

            return $exception;
        }

        $this->fail('Expected '.$problem->value);
    }
}
