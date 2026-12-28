<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Filament\Impersonation\ReadOnlyActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Cuenta justificativa» of a grant: its sheet to print, its workbook and its vouchers together. The
 * first two only read, so they are marked for a read-only impersonation. All need `treasury.view_any`.
 */
final class GrantAccountActions
{
    public const string PRINT = 'printAccount';

    public const string XLSX = 'exportAccount';

    /**
     * There is nothing to justify until it is granted
     */
    public static function menu(): ActionGroup
    {
        return ActionGroup::make([self::print(), self::xlsx(), VoucherArchiveAction::make()])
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
                // Read once, whichever asks first
                $account = null;
                $read = static function () use ($record, &$account): GrantAccountDTO {
                    return $account ??= app(GrantAccountInterface::class)->of($record->id);
                };

                return ExportAction::download(static fn (): array => GrantAccountTexts::sheets($read()), static fn (): string => GrantAccountTexts::fileName($read()), static fn (): string => GrantAccountTexts::title($read()));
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
