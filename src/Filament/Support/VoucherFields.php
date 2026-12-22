<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use DateTimeImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * The vouchers of an entry in a form: the same when it is entered and afterwards
 */
final class VoucherFields
{
    public const string NAME = 'vouchers';

    public static function repeater(): Repeater
    {
        return Repeater::make(self::NAME)
            ->hiddenLabel()
            ->addActionLabel(self::text('add'))
            ->defaultItems(0)
            ->maxItems(VoucherList::MAX)
            ->reorderable(false)
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                // Which one it was: only an id of this same entry means anything to the service
                Hidden::make('id'),

                TextInput::make('url')
                    ->label(self::text('fields.url'))
                    ->helperText(self::text('helpers.url'))
                    ->placeholder('https://')
                    ->required()
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (Voucher::link($value) === null) {
                            $fail(self::text('validation.url'));
                        }
                    }),

                TextInput::make('document_number')
                    ->label(self::text('fields.document_number'))
                    ->helperText(self::text('helpers.document_number'))
                    ->maxLength(Voucher::DOCUMENT_NUMBER_MAX_LENGTH),

                DatePicker::make('issued_on')
                    ->label(self::text('fields.issued_on'))
                    ->native(false)
                    ->displayFormat('d/m/Y'),

                TextInput::make('issuer_tax_id')
                    ->label(self::text('fields.issuer_tax_id'))
                    ->helperText(self::text('helpers.issuer_tax_id'))
                    ->maxLength(Voucher::TAX_ID_MAX_LENGTH + 10)
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_string($value) || Voucher::taxId($value) === null) {
                            $fail(self::text('validation.issuer_tax_id'));
                        }
                    }),
            ]);
    }

    /**
     * @return list<array<string, string|null>>
     */
    public static function fill(VoucherList $vouchers): array
    {
        return array_map(static fn (Voucher $voucher): array => [
            'id' => $voucher->id,
            'url' => $voucher->url,
            'document_number' => $voucher->documentNumber,
            'issued_on' => $voucher->issuedOn?->format('Y-m-d'),
            'issuer_tax_id' => $voucher->issuerTaxId,
        ], $vouchers->vouchers);
    }

    /**
     * What the form holds, as the services take it
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data): VoucherList
    {
        $rows = $data[self::NAME] ?? null;
        $vouchers = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $value = static fn (string $key): ?string => is_array($row) && is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;
            $vouchers[] = new Voucher($value('id'), $value('url') ?? '', $value('document_number'), self::day($value('issued_on')), $value('issuer_tax_id'));
        }

        return new VoucherList($vouchers);
    }

    /**
     * A day as the date fields send it, with a time beside it or not
     *
     * @throws InvalidArgumentException when it is not one
     */
    public static function day(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $typed = substr($value, 0, 10);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $typed);

        // PHP takes 31 February as the 3rd of March
        return $day instanceof DateTimeImmutable && $day->format('Y-m-d') === $typed ? $day : throw new InvalidArgumentException('Not a day');
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('vouchers.'.$key);
    }
}
