<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\GrantAccountTexts;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * The account of a grant on paper: a page of the panel drawn on its own sheet, without the panel
 * around it, that the browser prints or saves as PDF. Only with `treasury.view_any`
 * (TreasuryGrantPolicy::exportAny()). It only reads, so it opens while an administrator only looks, and
 * then says so on screen.
 */
final class PrintGrantAccount extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TreasuryGrantResource::class;

    protected string $view = 'treasury::filament.grant-account-print';

    public function mount(int|string $record): void
    {
        // Whoever may not print learns nothing, not even whether the grant exists
        $this->onlyWhoeverMayPrint();
        abort_unless(is_string($record) && Str::isUuid($record), 404);
        $this->record = $this->resolveRecord($record);
        abort_unless(GrantStatus::from($this->grant()->status)->wasGranted(), 404);
    }

    /**
     * Asked again in every request the open sheet makes
     */
    public function hydrate(): void
    {
        $this->onlyWhoeverMayPrint();
        abort_unless(GrantStatus::from($this->grant()->status)->wasGranted(), 404);
    }

    private function onlyWhoeverMayPrint(): void
    {
        abort_unless(Gate::allows('exportAny', TreasuryGrantModel::class), 403);
    }

    public function getTitle(): string
    {
        return $this->grant()->label();
    }

    public function render(): View
    {
        $account = app(GrantAccountInterface::class)->of($this->grant()->id);
        /** @var view-string $view */
        $view = $this->view;

        return view($view, [
            'account' => $account,
            'facts' => GrantAccountTexts::facts($account),
            'groups' => GrantAccountTexts::byCategory($account),
            'backUrl' => TreasuryGrantResource::getUrl('view', ['record' => $this->grant()]),
            'impersonation' => $this->impersonationNotice(),
        ])->layout('treasury::filament.print-layout', ['title' => GrantAccountTexts::text('title').' · '.$this->grant()->label()]);
    }

    /**
     * The sheet has no panel around it, so it says on screen (never on paper) that an administrator
     * is impersonating, as the panel's band would; null otherwise
     */
    private function impersonationNotice(): ?string
    {
        $impersonation = app(ImpersonationContextInterface::class);
        $mode = $impersonation->mode();

        if (! $impersonation->isActive() || ! $mode instanceof ImpersonationMode) {
            return null;
        }

        $target = $impersonation->target();

        return TreasuryTexts::text('print.impersonating', [
            'name' => TreasuryTexts::person($target instanceof UserModel ? $target : null),
            'mode' => TreasuryTexts::text('print.impersonation_modes.'.$mode->value),
        ]);
    }

    private function grant(): TreasuryGrantModel
    {
        $record = $this->getRecord();

        return $record instanceof TreasuryGrantModel ? $record : abort(404);
    }
}
