<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Statements;

use Modules\Treasury\Domain\ValueObjects\StatementText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'spaces' => ["  TRANSF.\u{A0}  DE\tALGUIEN \r\n", 'TRANSF. DE ALGUIEN'];
        yield 'an IBAN' => ['RECIBO ES9121000418450200051332 LUZ', 'RECIBO ES•• •••• 1332 LUZ'];
        yield 'an IBAN in groups, with a word after it' => ['A ES91 2100 0418 4502 0005 1332 CUOTA', 'A ES•• •••• 1332 CUOTA'];
        yield 'a foreign one' => ['VON DE89370400440532013000.', 'VON DE•• •••• 3000.'];
        yield 'two of them' => ['ES9121000418450200051332/DE89 3704 0044 0532 0130 00', 'ES•• •••• 1332/DE•• •••• 3000'];
        yield 'two in a row, with a space alone between them' => ['DE ES9121000418450200051332 ES7921000813610123456789 X', 'DE ES•• •••• 1332 ES•• •••• 6789 X'];
        yield 'two in groups in a row' => ['ES91 2100 0418 4502 0005 1332 DE89 3704 0044 0532 0130 00', 'ES•• •••• 1332 DE•• •••• 3000'];
        yield 'after something that looks like one' => ['AB12 ES9121000418450200051332', 'AB12 ES•• •••• 1332'];
        yield 'stuck to other words' => ['IBANES9121000418450200051332CUOTA', 'IBANES•• •••• 1332CUOTA'];
        yield 'after letters with accents' => ['ÑÁ ES9121000418450200051332 Ñ', 'ÑÁ ES•• •••• 1332 Ñ'];
        yield 'an account without the letters' => ['CTA 2100-0418-45-0200051332 X 21000418450200051332', 'CTA •••• 1332 X •••• 1332'];
        yield 'an IBAN with hyphens' => ['A ES91-2100-0418-4502-0005-1332 CUOTA', 'A ES•• •••• 1332 CUOTA'];
        yield 'an IBAN with points' => ['A ES91.2100.0418.45.0200051332', 'A ES•• •••• 1332'];
        yield 'a foreign one with hyphens' => ['DE89-3704-0044-0532-0130-00', 'DE•• •••• 3000'];
        yield 'an IBAN with other control digits' => ['A ES12 2100 0418 4502 0005 1332 CUOTA', 'A •••• 1332 CUOTA'];
        yield 'one with other control digits stuck to a word' => ['RECIBOES1221000418450200051332', 'RECIBO•••• 1332'];
        yield 'an account in groups of four' => ['CTA 2100 0418 4502 0005 1332 X', 'CTA •••• 1332 X'];
        yield 'an account with points' => ['CTA 2100.0418.45.0200051332', 'CTA •••• 1332'];
        yield 'an account after another number' => ['REC 12 2100 0418 45 0200051332', 'REC 12 •••• 1332'];
        yield 'a card with points' => ['4111.1111.1111.1111', '•••• 1111'];
        yield 'a card' => ['COMPRA TARJ. 4111 1111 1111 1111 SUPER', 'COMPRA TARJ. •••• 1111 SUPER'];
        yield 'numbers that are neither' => ['FACTURA 2026000123456789 ES12ABC', 'FACTURA 2026000123456789 ES12ABC'];
        yield 'control and direction characters' => ["A\u{202E}B\x07C", 'ABC'];
    }

    #[DataProvider('texts')]
    public function test_it_keeps_no_account_number(string $written, string $kept): void
    {
        $this->assertSame($kept, StatementText::clean($written));
        $this->assertSame($kept, StatementText::clean($kept));
    }

    public function test_it_is_cut_once_its_numbers_are_out(): void
    {
        $text = StatementText::clean(str_repeat('X', StatementText::MAX_LENGTH - 5).' ES9121000418450200051332');

        $this->assertSame(StatementText::MAX_LENGTH, mb_strlen($text));
        $this->assertStringNotContainsString('9121', $text);
    }

    public function test_two_texts_are_the_same_whatever_their_capitals_accents_and_spaces(): void
    {
        $this->assertSame(StatementText::comparable('Transferéncia  de España'), StatementText::comparable('TRANSFERENCIA DE ESPAÑA'));
        $this->assertNotSame(StatementText::comparable('Cuota 1'), StatementText::comparable('Cuota 2'));
    }
}
