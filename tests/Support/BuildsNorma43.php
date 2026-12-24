<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

/**
 * Files of the «Norma 43» made up record by record, as the notebook of the banks lays them out
 */
trait BuildsNorma43
{
    /** ES91 2100 0418 4502 0005 1332 without its control digits: bank, branch and account */
    protected const string BANK_ACCOUNT = '210004180200051332';

    /**
     * One account, with the totals its movements give unless told otherwise
     *
     * @param  list<array{0: string, 1: int, 2?: string}>  $moves  day (AAMMDD), cents with sign, text
     * @param  array<string, mixed>  $but
     */
    protected function norma43Account(array $moves, int $opening = 10_000, string $from = '260301', string $to = '260331', array $but = []): string
    {
        $account = (string) ($but['account'] ?? self::BANK_ACCOUNT);
        $currency = (string) ($but['currency'] ?? '978');
        $records = [$this->record('11'.$account.$from.$to.$this->signed($opening, 14).$currency.'3'.'ASOCIACION DE EJEMPLO')];
        [$debits, $credits] = [[], []];

        foreach ($moves as $move) {
            [$day, $cents] = $move;
            $cents < 0 ? $debits[] = -$cents : $credits[] = $cents;
            $records[] = $this->record('22'.'    '.'0418'.$day.$day.'04'.'000'.$this->signed($cents, 14).str_repeat('0', 10).str_repeat('0', 12));

            foreach (array_values(mb_str_split($move[2] ?? 'MOVIMIENTO', 76)) as $index => $text) {
                $records[] = $this->record('23'.sprintf('%02d', $index + 1).$text);
            }
        }

        $closing = $but['closing'] ?? $opening + array_sum($credits) - array_sum($debits);
        $records[] = $this->record('33'.$account
            .sprintf('%05d%014d', $but['debits'] ?? count($debits), array_sum($debits))
            .sprintf('%05d%014d', count($credits), $but['credited'] ?? array_sum($credits))
            .$this->signed((int) $closing, 14).$currency);

        return implode('', $records);
    }

    protected function norma43(string ...$accounts): string
    {
        $records = implode('', $accounts);

        return $records.$this->record('88'.str_repeat('9', 18).sprintf('%06d', substr_count($records, "\r\n")));
    }

    protected function record(string $text): string
    {
        return mb_str_pad($text, 80)."\r\n";
    }

    private function signed(int $cents, int $length): string
    {
        return ($cents < 0 ? '1' : '2').str_pad((string) abs($cents), $length, '0', STR_PAD_LEFT);
    }
}
