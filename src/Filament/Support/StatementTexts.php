<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use DateTimeInterface;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\StatementPreviewDTO;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Domain\Enums\StatementColumn;
use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Throwable;

/**
 * How the statements of the bank read in the panel
 */
final class StatementTexts
{
    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('statements.'.$key, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function choice(string $key, int $count, array $replace = []): string
    {
        return trans_choice('treasury::messages.statements.'.$key, $count, ['count' => (string) $count, ...$replace]);
    }

    public static function refusal(StatementRefusal $refusal, ?string $name = null): string
    {
        return self::text('refusals.'.$refusal->value, ['name' => (string) $name]);
    }

    /**
     * Why a file is not imported, or something is not done; null for what is a fault of the program
     */
    public static function failure(Throwable $failure): ?string
    {
        return match (true) {
            $failure instanceof SpreadsheetReadException => $failure->userMessage(),
            $failure instanceof StatementRefusedException => self::refusal($failure->reason, $failure->name),
            $failure instanceof StatementUnreadableException => self::text('problems.'.$failure->problem->value, [
                'row' => (string) $failure->row,
                'column' => $failure->column instanceof StatementColumn ? self::text('import.fields.'.$failure->column->value) : '',
                'lines' => (string) StatementImportServiceInterface::MAX_LINES,
            ]),
            $failure instanceof StatementNotFoundException => self::text('imports.gone'),
            $failure instanceof AccountNotFoundException => TreasuryTexts::text('accounts.gone'),
            $failure instanceof InvalidArgumentException => self::text('import.columns_invalid'),
            default => null,
        };
    }

    /**
     * What importing a file does, a line for each thing there is to say
     *
     * @return array{period: string, new: string, details: list<string>, warnings: list<string>}
     */
    public static function preview(StatementPreviewDTO $preview): array
    {
        $said = static fn (string $key, int $count): ?string => $count === 0 ? null : self::choice('preview.'.$key, $count);

        return [
            'period' => self::text('preview.period', ['from' => self::day($preview->from), 'to' => self::day($preview->to)]),
            'new' => self::choice('preview.new', $preview->new),
            'details' => array_values(array_filter([
                $said('blocked', $preview->blocked),
                $said('known', $preview->known),
                $said('before_start', $preview->beforeStart),
                $said('approved', $preview->approved),
                $said('later', $preview->later),
                $preview->passedOver === [] ? null : self::choice('preview.passed_over', count($preview->passedOver), ['from' => (string) min($preview->passedOver), 'to' => (string) max($preview->passedOver)]),
                $preview->closing instanceof Money ? self::text('preview.closing', ['amount' => TreasuryTexts::money($preview->closing)]) : null,
            ])),
            'warnings' => array_values(array_filter([
                $said('doubtful', count($preview->doubtful)),
                $preview->gap instanceof Money ? self::text('preview.gap', ['amount' => TreasuryTexts::money(Money::fromCents(abs($preview->gap->cents)))]) : null,
                ...array_map(static fn (StatementNotice $notice): string => self::text('notices.'.$notice->value), $preview->notices),
            ])),
        ];
    }

    /**
     * «02/03/2026 · CUOTA · +30,00 €»
     */
    public static function move(StatementMove $move): string
    {
        return implode(' · ', [self::day($move->on), $move->text === '' ? self::text('no_text') : $move->text, TreasuryTexts::signedMoney($move->amount)]);
    }

    private static function day(DateTimeInterface $day): string
    {
        return $day->format('d/m/Y');
    }
}
