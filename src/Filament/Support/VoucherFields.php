<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Http\Rules\AcceptedPrivateFile;
use Closure;
use DateTimeImmutable;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Modules\Treasury\Application\DTOs\VoucherDraftDTO;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Exceptions\VoucherFileRefusedException;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * The vouchers of an entry in a form: the same when it is entered and afterwards
 */
final class VoucherFields
{
    public const string NAME = 'vouchers';

    public const string CONFIRMATION = 'losing_files';

    public static function repeater(): Repeater
    {
        return Repeater::make(self::NAME)
            ->label(self::text('title'))
            ->hiddenLabel()
            ->addActionLabel(self::text('add'))
            ->defaultItems(0)
            ->maxItems(VoucherList::MAX)
            ->reorderable(false)
            // What is asked before a file goes is outside the list
            ->partiallyRenderAfterActionsCalled(false)
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                // Which one it was: only an id of this same entry means anything to the service
                Hidden::make('id'),
                // Only to be read: which file it has is asked to the service again when saving
                Hidden::make('stored')->dehydrated(false),

                TextEntry::make('stored_file')
                    ->label(self::text('fields.stored_file'))
                    ->state(static fn (Get $get): string => self::string($get('stored')) ?? '')
                    ->visible(static fn (Get $get): bool => self::string($get('stored')) !== null)
                    ->color('primary')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(static fn (Get $get): ?string => self::string($get('id')) === null ? null : route('treasury.vouchers.file', ['voucher' => self::string($get('id'))]), shouldOpenInNewTab: true),

                Checkbox::make('remove_file')
                    ->label(self::text('fields.remove_file'))
                    ->visible(static fn (Get $get): bool => self::string($get('stored')) !== null && ! TemporaryUploads::of($get('file')) instanceof TemporaryUploadedFile)
                    ->live(),

                FileUpload::make('file')
                    ->label(static fn (Get $get): string => self::text(self::string($get('stored')) === null ? 'fields.file' : 'fields.replacement_file'))
                    ->helperText(static fn (): string => self::isImpersonating() ? self::text('validation.impersonating') : self::text('helpers.file', [
                        'kinds' => implode(', ', PrivateFileKind::labels(VoucherFile::KINDS)),
                        'size' => PrivateFileRefusedException::megabytes(VoucherFile::MAX_BYTES),
                    ]))
                    // The core's store is outside of what an impersonation undoes
                    ->disabled(self::isImpersonating(...))
                    // The concrete types, so a phone hands over a JPEG and not its own format
                    ->acceptedFileTypes(array_map(static fn (PrivateFileKind $kind): string => $kind->mimeType(), VoucherFile::KINDS))
                    ->rules([new AcceptedPrivateFile(VoucherFile::KINDS, VoucherFile::MAX_BYTES)])
                    ->maxSize(intdiv(VoucherFile::MAX_BYTES, 1024))
                    // It goes to the private store when saving, never to a public disk
                    ->storeFiles(false)
                    ->previewable(false)
                    ->live()
                    ->columnSpanFull(),

                TextInput::make('url')
                    ->label(self::text('fields.url'))
                    ->helperText(self::text('helpers.url'))
                    ->placeholder('https://')
                    ->rule(static fn (Get $get): VoucherLinkRule => new VoucherLinkRule(self::hasFile($get('stored'), $get('remove_file'), $get('file')))),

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
     * Asked before saving when some file is going to be deleted. Whether it is needed is worked out
     * from the files the entry has, not from what the form says of them.
     */
    public static function confirmation(): Checkbox
    {
        return Checkbox::make(self::CONFIRMATION)
            ->label(self::text('losing_confirmation'))
            ->helperText(self::text('losing_files'))
            ->visible(static fn (Get $get, TreasuryEntryModel $record): bool => self::isLosing($get(self::NAME), app(VoucherServiceInterface::class)->of($record->id)))
            ->accepted()
            ->required();
    }

    /**
     * @return list<array<string, string|null>>
     */
    public static function fill(VoucherList $vouchers): array
    {
        return array_map(static fn (Voucher $voucher): array => [
            'id' => $voucher->id,
            'stored' => $voucher->file instanceof VoucherFile ? self::told($voucher->file) : null,
            'url' => $voucher->url,
            'document_number' => $voucher->documentNumber,
            'issued_on' => $voucher->issuedOn?->format('Y-m-d'),
            'issuer_tax_id' => $voucher->issuerTaxId,
        ], $vouchers->vouchers);
    }

    /**
     * Stores the new files the form holds and has its vouchers written; one the store refuses is said
     * beside its field, and nothing is written. What was uploaded goes from the server once it is
     * saved; when anything else fails it stays, to try again.
     *
     * @template T
     *
     * @param  string  $path  of the list in the page
     * @param  array<array-key, mixed>  $data
     * @param  VoucherList  $stored  the vouchers there are
     * @param  Closure(VoucherList): T  $write
     * @return T
     *
     * @throws InvalidArgumentException when something in the form is not valid
     * @throws ValidationException when a file is refused
     */
    public static function storing(Component $page, string $path, array $data, VoucherList $stored, Closure $write): mixed
    {
        $rows = is_array($data[self::NAME] ?? null) ? array_values($data[self::NAME]) : [];

        try {
            $written = app(VoucherFilesInterface::class)->storing(self::read($rows, $stored), $write);
        } catch (VoucherFileRefusedException $refused) {
            throw self::refused($page, $path, $refused);
        }

        foreach ($rows as $row) {
            $upload = TemporaryUploads::of($row['file'] ?? null);

            if ($upload instanceof TemporaryUploadedFile) {
                TemporaryUploads::forget($upload);
            }
        }

        return $written;
    }

    /**
     * «PDF, 240 KB»
     */
    public static function told(VoucherFile $file): string
    {
        return self::kindAndSize($file->kind, $file->bytes);
    }

    /**
     * The same, from what the history keeps (VoucherFile::told() and toldAfter())
     */
    public static function toldInHistory(string $kept): string
    {
        [$kind, $bytes, $isOther] = [...explode(' ', $kept, 3), '', ''];
        $kind = PrivateFileKind::tryFrom($kind);

        if (! $kind instanceof PrivateFileKind) {
            return $kept;
        }

        $told = self::kindAndSize($kind, (int) $bytes);

        return $isOther === '' ? $told : self::text('other_file', ['file' => $told]);
    }

    /**
     * Takes from the server what the form holds, once it is of no use, and from the form too
     */
    public static function forgetUploads(Component $page, string $path): void
    {
        $rows = data_get($page, $path);

        foreach (is_array($rows) ? $rows : [] as $key => $row) {
            $upload = TemporaryUploads::of(is_array($row) ? $row['file'] ?? null : null);

            if ($upload instanceof TemporaryUploadedFile) {
                TemporaryUploads::forget($upload);
                data_set($page, $path.'.'.$key.'.file', []);
            }
        }
    }

    private static function kindAndSize(PrivateFileKind $kind, int $bytes): string
    {
        $megabytes = $bytes / (1024 * 1024);

        return self::text('file', ['kind' => $kind->label(), 'size' => $megabytes >= 1
            ? number_format($megabytes, 1, TreasuryTexts::text('common.decimal_separator'), '').' MB'
            : max(1, (int) round($bytes / 1024)).' KB']);
    }

    /**
     * What the form holds, as the services take it. The file a voucher has already is the one that is
     * stored for it, whatever the form says.
     *
     * @param  list<mixed>  $rows
     * @return list<VoucherDraftDTO>
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    private static function read(array $rows, VoucherList $stored): array
    {
        $files = [];

        foreach ($stored->vouchers as $voucher) {
            $files[(string) $voucher->id] = $voucher->file;
        }

        return array_map(static function (mixed $row) use ($files): VoucherDraftDTO {
            $row = is_array($row) ? $row : [];
            $value = static fn (string $key): ?string => self::string($row[$key] ?? null);
            $path = TemporaryUploads::of($row['file'] ?? null)?->getRealPath();

            return new VoucherDraftDTO(
                $value('id'),
                $value('url'),
                $value('document_number'),
                self::day($value('issued_on')),
                $value('issuer_tax_id'),
                ($row['remove_file'] ?? false) === true ? null : $files[(string) $value('id')] ?? null,
                self::string($path),
            );
        }, $rows);
    }

    private static function refused(Component $page, string $path, VoucherFileRefusedException $refused): ValidationException
    {
        if ($refused->place === null) {
            return ValidationException::withMessages([$path => trans_choice('treasury::messages.vouchers.validation.too_many_files', VoucherFilesInterface::MAX_NEW)]);
        }

        $rows = data_get($page, $path);
        $field = $path.'.'.(array_keys(is_array($rows) ? $rows : [])[$refused->place] ?? $refused->place).'.file';
        $cause = $refused->cause;
        $isImpersonating = $cause instanceof PrivateFileRefusedException && $cause->reason === PrivateFileRefusal::Impersonating;

        if ($cause instanceof PrivateFileRefusedException && ! $isImpersonating) {
            // It will not be taken next time either
            $upload = TemporaryUploads::of(data_get($page, $field));
            $upload instanceof TemporaryUploadedFile ? TemporaryUploads::forget($upload) : null;
            data_set($page, $field, []);
        }

        return ValidationException::withMessages([$field => match (true) {
            $isImpersonating => self::text('validation.impersonating'),
            $cause instanceof PrivateFileRefusedException => $cause->userMessage(),
            default => (string) __('validation.private_file_unavailable'),
        }]);
    }

    /**
     * Whether some file there is would have no voucher any more
     */
    private static function isLosing(mixed $rows, VoucherList $stored): bool
    {
        $kept = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && ($row['remove_file'] ?? false) !== true && ! TemporaryUploads::of($row['file'] ?? null) instanceof TemporaryUploadedFile) {
                $kept[] = $row['id'] ?? null;
            }
        }

        return array_any($stored->vouchers, static fn (Voucher $voucher): bool => $voucher->file instanceof VoucherFile && ! in_array($voucher->id, $kept, true));
    }

    private static function hasFile(mixed $stored, mixed $isRemoved, mixed $upload): bool
    {
        return (self::string($stored) !== null && $isRemoved !== true) || TemporaryUploads::of($upload) instanceof TemporaryUploadedFile;
    }

    private static function isImpersonating(): bool
    {
        return app(ImpersonationContextInterface::class)->isActive();
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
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

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('vouchers.'.$key, $replace);
    }
}
