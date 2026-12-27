<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveStandingDTO;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\VoucherArchiveRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

/**
 * «Descargar los justificantes» of a grant, with `treasury.view_any`. Its dialog says how the ZIP is and
 * asks again while it is being prepared. Not marked for a read-only impersonation: it opens there, and
 * nothing can be asked for.
 */
final class VoucherArchiveAction
{
    /** In the address of the notices: never rename it */
    public const string NAME = 'voucherArchive';

    public static function make(): Action
    {
        return Action::make(self::NAME)
            ->label(self::text('label'))
            ->icon('heroicon-o-archive-box-arrow-down')
            ->authorize(static fn (): bool => Gate::allows('exportAny', TreasuryGrantModel::class))
            ->visible(static fn (TreasuryGrantModel $record): bool => GrantStatus::from($record->status)->wasGranted())
            ->modalHeading(self::text('heading'))
            ->modalWidth(Width::Large)
            ->modalContent(static fn (TreasuryGrantModel $record): View => self::content($record))
            ->modalSubmitAction(static fn (Action $action, TreasuryGrantModel $record): Action|false => self::submit($action, $record))
            ->modalCancelActionLabel(TreasuryTexts::text('history.close'))
            ->action(static function (Action $action, TreasuryGrantModel $record): void {
                try {
                    app(VoucherArchivesInterface::class)->request($record->id, EntryActions::actor());
                } catch (VoucherArchiveRefusedException $refused) {
                    EntryActions::tell(self::text('refusals.'.$refused->reason->value));
                } catch (GrantNotFoundException) {
                    EntryActions::tell(TreasuryTexts::text('grants.gone'));

                    return;
                }

                // It stays open and says how it goes
                $action->halt();
            });
    }

    private static function content(TreasuryGrantModel $record): View
    {
        $archives = app(VoucherArchivesInterface::class);
        $vouchers = $archives->vouchersOf($record->id);
        $standing = $archives->standing($vouchers);
        $count = count($vouchers->withFile());
        /** @var view-string $view */
        $view = 'treasury::filament.voucher-archive';

        return view($view, [
            'isPending' => $standing->status === VoucherArchiveStatus::Pending,
            'isReady' => $standing->status === VoucherArchiveStatus::Ready,
            'files' => match (true) {
                $vouchers->lines === [] => self::text('no_expenses'),
                $count === 0 => self::text('no_files'),
                default => self::counted('files', $count, ['size' => TreasuryTexts::size($vouchers->bytes())]),
            },
            'missing' => [...self::missing($vouchers, $count), ...$record->spent_before_cents === null ? [] : [self::text('spent_before', ['amount' => TreasuryTexts::money(Money::fromCents($record->spent_before_cents))])]],
            'tooBig' => $archives->refusal($vouchers) === VoucherArchiveRefusal::TooBig
                ? self::text('too_big', ['size' => TreasuryTexts::size($vouchers->bytes()), 'max' => TreasuryTexts::size(VoucherArchiveRules::MAX_BYTES)])
                : null,
            'until' => $standing->expiresAt instanceof DateTimeImmutable ? app(TimezoneServiceInterface::class)->format($standing->expiresAt) : '',
            'url' => route('treasury.grants.vouchers', ['grant' => $record->id]),
            'failure' => self::failure($standing),
            'unreadable' => self::unreadable($standing),
            // It may be the store: nothing is to be taken out until they fail again
            'help' => self::text($standing->isStoreDown ? 'store_down_help' : 'unreadable_help'),
        ]);
    }

    /**
     * Nothing to ask for while there is one, or when there cannot be any
     */
    private static function submit(Action $action, TreasuryGrantModel $record): Action|false
    {
        $archives = app(VoucherArchivesInterface::class);
        $vouchers = $archives->vouchersOf($record->id);
        $status = $archives->standing($vouchers)->status;

        if ($archives->refusal($vouchers) instanceof VoucherArchiveRefusal || $status === VoucherArchiveStatus::Pending || $status === VoucherArchiveStatus::Ready) {
            return false;
        }

        return $action->label(self::text($status === VoucherArchiveStatus::Failed ? 'prepare_again' : 'prepare'));
    }

    /**
     * What will not be in it, which the sheet inside tells one by one
     *
     * @return list<string>
     */
    private static function missing(GrantVouchersDTO $vouchers, int $files): array
    {
        $said = [
            ...$vouchers->onlyLinks() === 0 ? [] : [self::counted('only_links', $vouchers->onlyLinks())],
            ...$vouchers->withoutVoucher() === 0 ? [] : [self::counted('without_voucher', $vouchers->withoutVoucher())],
            ...$vouchers->lostTheirs() === 0 ? [] : [self::counted('forgotten', $vouchers->lostTheirs())],
        ];

        return $files === 0 ? [] : [...$said, ...$said === [] ? [] : [self::text('told_in_sheet')]];
    }

    private static function failure(VoucherArchiveStandingDTO $standing): ?string
    {
        return match (true) {
            $standing->status !== VoucherArchiveStatus::Failed => null,
            $standing->isStoreDown => self::text('store_down'),
            self::unreadable($standing) !== [] => self::counted('unreadable', count(self::unreadable($standing))),
            default => self::text('failed'),
        };
    }

    /**
     * The entries of those that could not be read, as they are now: one taken out meanwhile is not told
     *
     * @return list<array{url: string, text: string}>
     */
    private static function unreadable(VoucherArchiveStandingDTO $standing): array
    {
        return array_values(TreasuryVoucherModel::query()->with('entry')->whereKey($standing->unreadable)->whereHas('entry')->orderBy('id')->get()
            ->map(static fn (TreasuryVoucherModel $voucher): array => [
                'url' => TreasuryEntryResource::getUrl('view', ['record' => $voucher->entry_id]),
                'text' => trim(TreasuryTexts::text('vouchers.download', [
                    'day' => (string) $voucher->entry?->occurred_on->format('d/m/Y'),
                    'concept' => (string) $voucher->entry?->concept,
                    'number' => (string) $voucher->document_number,
                ])),
            ])->all());
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function counted(string $key, int $count, array $replace = []): string
    {
        return trans_choice('treasury::messages.grants.vouchers.'.$key, $count, ['count' => $count, ...$replace]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.vouchers.'.$key, $replace);
    }
}
