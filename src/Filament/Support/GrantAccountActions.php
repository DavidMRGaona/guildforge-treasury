<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Filament\Impersonation\ReadOnlyActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Cuenta justificativa» of a grant: its sheet to print and its workbook. Both only read, so they are
 * marked for a read-only impersonation, and both need `treasury.view_any`.
 */
final class GrantAccountActions
{
    public const string PRINT = 'printAccount';

    public const string XLSX = 'exportAccount';

    private const string XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * There is nothing to justify until it is granted
     */
    public static function menu(): ActionGroup
    {
        return ActionGroup::make([self::print(), self::xlsx()])
            ->label(GrantAccountTexts::text('label'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->button();
    }

    private static function print(): Action
    {
        return self::reading(Action::make(self::PRINT), 'print', 'heroicon-o-printer')
            ->url(static fn (TreasuryGrantModel $record): string => TreasuryGrantResource::getUrl('account', ['record' => $record]))
            ->openUrlInNewTab();
    }

    private static function xlsx(): Action
    {
        return self::reading(Action::make(self::XLSX), 'xlsx', 'heroicon-o-table-cells')
            ->action(static function (TreasuryGrantModel $record): ?StreamedResponse {
                // Written whole before it is sent, so a failure is a notice rather than half a file
                try {
                    $account = app(GrantAccountInterface::class)->of($record->id);
                    $bytes = app(XlsxWorkbook::class)->bytes(GrantAccountTexts::sheets($account));
                } catch (RuntimeException|GrantNotFoundException $exception) {
                    report($exception);
                    EntryActions::tell(GrantAccountTexts::text('failed'));

                    return null;
                }

                return response()->streamDownload(static function () use ($bytes): void {
                    echo $bytes;
                }, GrantAccountTexts::fileName($account).'.xlsx', ['Content-Type' => self::XLSX_TYPE]);
            });
    }

    private static function reading(Action $action, string $text, string $icon): Action
    {
        return ReadOnlyActions::allow($action
            ->label(GrantAccountTexts::text($text))
            ->icon($icon)
            ->authorize(static fn (): bool => Gate::allows('exportAny', TreasuryGrantModel::class))
            ->visible(static fn (TreasuryGrantModel $record): bool => GrantStatus::from($record->status)->wasGranted()));
    }
}
