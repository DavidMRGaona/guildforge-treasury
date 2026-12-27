<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Filament\Impersonation\ReadOnlyActions;
use Closure;
use ErrorException;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Infrastructure\Export\CsvFile;
use Modules\Treasury\Infrastructure\Export\ExportFailedException;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use OpenSpout\Common\Exception\OpenSpoutException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Exportar» what a page shows, as a workbook or as CSV. It only reads, so it is marked for a
 * read-only impersonation, and it needs `treasury.view_any` (the policies' `exportAny`).
 */
final class ExportAction
{
    public const string NAME = 'export';

    public const string XLSX = 'xlsx';

    public const string CSV = 'csv';

    private const array TYPES = [
        self::XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        self::CSV => 'text/csv; charset=UTF-8',
    ];

    /**
     * @param  string  $text  where `heading`, `description`, `xlsx` and `csv` of its dialog are, under `exports`
     * @param  class-string<Model>  $model  whose policy decides
     * @param  Closure(object, Model|null, string): non-empty-list<ExportSheet>  $sheets  given the page, its record and the format; of CSV only the first is written
     * @param  Closure(Model|null): string  $fileName  without its extension
     * @param  Closure(Model|null): string  $title  which document it is, for the properties of the workbook
     */
    public static function make(string $text, string $model, Closure $sheets, Closure $fileName, Closure $title): Action
    {
        return ReadOnlyActions::allow(Action::make(self::NAME)
            ->label(self::text('label'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->authorize(static fn (): bool => Gate::allows('exportAny', $model))
            ->modalHeading(self::text($text.'.heading'))
            ->modalDescription(self::text($text.'.description'))
            ->schema([
                Radio::make('format')
                    ->label(self::text('format'))
                    ->options([self::XLSX => self::text('formats.xlsx'), self::CSV => self::text('formats.csv')])
                    ->descriptions([self::XLSX => self::text($text.'.xlsx'), self::CSV => self::text($text.'.csv')])
                    ->default(self::XLSX)
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('submit'))
            ->action(static function (object $livewire, ?Model $record, array $data) use ($sheets, $fileName, $title): ?StreamedResponse {
                $format = $data['format'] === self::CSV ? self::CSV : self::XLSX;

                return self::download(static fn (): array => $sheets($livewire, $record, $format), static fn (): string => $fileName($record), static fn (): string => $title($record), $format);
            }));
    }

    /**
     * Read and written whole before it is sent, so a failure is a notice rather than half a file. A
     * warning of PHP, as that of a full disk, comes as an ErrorException.
     *
     * @param  Closure(): non-empty-list<ExportSheet>  $sheets
     * @param  Closure(): string  $fileName  without its extension
     * @param  Closure(): string  $title  which document it is, for the properties of the workbook
     */
    public static function download(Closure $sheets, Closure $fileName, Closure $title, string $format = self::XLSX): ?StreamedResponse
    {
        try {
            $name = $fileName().'.'.$format;
            $bytes = $format === self::CSV ? app(CsvFile::class)->bytes($sheets()[0]) : app(XlsxWorkbook::class)->bytes($sheets(), $title());
        } catch (AnnualAccountsUnavailableException) {
            EntryActions::tell(TreasuryTexts::text('closing.unreadable.title'));

            return null;
        } catch (GrantNotFoundException) {
            EntryActions::tell(TreasuryTexts::text('grants.gone'));

            return null;
        } catch (RuntimeException|OpenSpoutException|ErrorException $exception) {
            report(new ExportFailedException($exception));
            EntryActions::tell(self::text('failed'));

            return null;
        }

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, $name, ['Content-Type' => self::TYPES[$format]]);
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('exports.'.$key);
    }
}
