<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Statement;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Domain\ValueObjects\StatementText;

/**
 * The records of one account of a Norma 43 file while they are read. Places are those of the
 * notebook, the first one being 1.
 */
final class Norma43Records
{
    private const string EURO = '978';

    private const string DEBIT = '1';

    private const string CREDIT = '2';

    /** Annex 2 of the notebook: what a movement is when the bank writes nothing else of it */
    private const array COMMON_CONCEPTS = [
        '01' => 'TALONES - REINTEGROS',
        '02' => 'ABONARÉS - ENTREGAS - INGRESOS',
        '03' => 'DOMICILIADOS - RECIBOS - LETRAS - PAGOS POR SU CTA.',
        '04' => 'GIROS - TRANSFERENCIAS - TRASPASOS - CHEQUES',
        '05' => 'AMORTIZACIONES PRÉSTAMOS, CRÉDITOS, ETC.',
        '06' => 'REMESAS EFECTOS',
        '07' => 'SUSCRIPCIONES - DIV. PASIVOS - CANJES',
        '08' => 'DIV. CUPONES - PRIMA JUNTA - AMORTIZACIONES',
        '09' => 'OPERACIONES DE BOLSA Y/O COMPRA/VENTA VALORES',
        '10' => 'CHEQUES GASOLINA',
        '11' => 'CAJERO AUTOMÁTICO',
        '12' => 'TARJETAS DE CRÉDITO - TARJETAS DÉBITO',
        '13' => 'OPERACIONES EXTRANJERO',
        '14' => 'DEVOLUCIONES E IMPAGADOS',
        '15' => 'NÓMINAS - SEGUROS SOCIALES',
        '16' => 'TIMBRES - CORRETAJE - PÓLIZA',
        '17' => 'INTERESES - COMISIONES - CUSTODIA - GASTOS E IMPUESTOS',
        '98' => 'ANULACIONES - CORRECCIONES ASIENTO',
        '99' => 'VARIOS',
    ];

    private readonly string $number;

    private readonly string $currency;

    private readonly DateTimeImmutable $from;

    private readonly DateTimeImmutable $to;

    private readonly Money $opening;

    /** @var list<array{row: int, on: DateTimeImmutable, valueOn: DateTimeImmutable|null, isDebit: bool, amount: Money, concept: string, texts: list<string>, reference: string}> */
    private array $moves = [];

    public function __construct(#[\SensitiveParameter] string $header, int $row)
    {
        $this->number = self::digits($header, 3, 18, $row);
        $this->from = $this->day($header, 21, $row);
        $this->to = $this->day($header, 27, $row);
        $this->opening = $this->signed($header, 33, 34, $row);
        $this->currency = self::digits($header, 48, 3, $row);
    }

    public function hasMoves(): bool
    {
        return $this->moves !== [];
    }

    public function addMove(#[\SensitiveParameter] string $record, int $row): void
    {
        $this->moves[] = [
            'row' => $row,
            'on' => $this->day($record, 11, $row),
            // Some banks leave it in zeros
            'valueOn' => self::field($record, 17, 6) === '000000' ? null : $this->day($record, 17, $row),
            'isDebit' => self::field($record, 28, 1) === self::DEBIT,
            'amount' => $this->signed($record, 28, 29, $row),
            'concept' => self::field($record, 23, 2),
            'texts' => [],
            'reference' => trim(self::field($record, 65, 16)),
        ];
    }

    /**
     * Both fields as one: texts longer than the first go on in the second, with no space between
     */
    public function addText(#[\SensitiveParameter] string $record): void
    {
        $move = array_pop($this->moves);

        if ($move !== null) {
            $move['texts'][] = self::field($record, 5, 76);
            $this->moves[] = $move;
        }
    }

    public function close(#[\SensitiveParameter] string $record, int $row): Norma43Account
    {
        $closing = $this->signed($record, 59, 60, $row);
        [$debits, $credits] = [[], []];
        $balance = $this->opening;
        $moves = [];

        foreach ($this->moves as $move) {
            $move['isDebit'] ? $debits[] = $move['amount'] : $credits[] = $move['amount'];
            $balance = $balance->plus($move['amount']);
            $moves[] = new StatementMove($move['row'], $move['on'], $move['valueOn'], $move['amount'], $this->textOf($move['texts'], $move['reference'], $move['concept']), $balance);
        }

        $squares = self::digits($record, 3, 18, $row) === $this->number
            && (int) self::digits($record, 21, 5, $row) === count($debits)
            && (int) self::digits($record, 26, 14, $row) === -Money::sum($debits)->cents
            && (int) self::digits($record, 40, 5, $row) === count($credits)
            && (int) self::digits($record, 45, 14, $row) === Money::sum($credits)->cents
            && $closing->cents === $balance->cents;

        return new Norma43Account($this->number, new Statement($this->from, $this->to, $moves, $this->opening, $closing), match (true) {
            $this->currency !== self::EURO => StatementProblem::Currency,
            ! $squares => StatementProblem::Totals,
            default => null,
        });
    }

    /**
     * @param  int  $from  as the notebook counts, from 1
     *
     * @throws StatementUnreadableException when it is anything else
     */
    public static function digits(#[\SensitiveParameter] string $record, int $from, int $length, int $row): string
    {
        $field = self::field($record, $from, $length);

        return preg_match('/^\d+$/D', $field) === 1 ? $field : throw StatementUnreadableException::because(StatementProblem::Record, $row);
    }

    /**
     * @param  list<string>  $texts
     */
    private function textOf(array $texts, string $reference, string $concept): string
    {
        $text = StatementText::clean(implode('', $texts));
        // A reference of zeros is none
        $reference = trim($reference, '0 ') === '' ? '' : StatementText::clean($reference);

        return match (true) {
            $text !== '' && ($reference === '' || str_contains($text, $reference)) => $text,
            $text !== '' => StatementText::clean($text.' '.$reference),
            $reference !== '' => $reference,
            default => self::COMMON_CONCEPTS[$concept] ?? self::COMMON_CONCEPTS['99'],
        };
    }

    private static function field(#[\SensitiveParameter] string $record, int $from, int $length): string
    {
        return mb_substr($record, $from - 1, $length);
    }

    /**
     * AAMMDD, always of this century
     */
    private function day(#[\SensitiveParameter] string $record, int $from, int $row): DateTimeImmutable
    {
        $written = '20'.self::digits($record, $from, 6, $row);
        $day = DateTimeImmutable::createFromFormat('!Ymd', $written);

        return $day instanceof DateTimeImmutable && $day->format('Ymd') === $written ? $day : throw StatementUnreadableException::because(StatementProblem::Record, $row);
    }

    /**
     * Fourteen digits, the last two of cents, and the key that says whether they are a debit
     */
    private function signed(#[\SensitiveParameter] string $record, int $keyAt, int $from, int $row): Money
    {
        $amount = Money::fromCents((int) self::digits($record, $from, 14, $row));

        return match (self::field($record, $keyAt, 1)) {
            self::DEBIT => Money::zero()->minus($amount),
            self::CREDIT => $amount,
            default => throw StatementUnreadableException::because(StatementProblem::Record, $row),
        };
    }
}
