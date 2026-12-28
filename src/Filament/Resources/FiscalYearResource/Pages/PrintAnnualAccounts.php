<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Application\Services\SiteBrandingServiceInterface;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Support\AnnualAccountsTexts;
use Modules\Treasury\Filament\Support\TellsImpersonation;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * The annual accounts on paper: a page of the panel drawn on its own sheet, that the browser prints
 * or saves as PDF. All of it comes from ClosingServiceInterface::show(), so what is printed is what
 * was closed and approved, and when that cannot be read nothing is worked out in its place. Only with
 * `treasury.view_any` (TreasuryFiscalYearPolicy::exportAny()). It only reads, so it opens while an
 * administrator only looks.
 */
final class PrintAnnualAccounts extends Page
{
    use InteractsWithRecord;
    use TellsImpersonation;

    protected static string $resource = FiscalYearResource::class;

    protected string $view = 'treasury::filament.annual-accounts-print';

    public function mount(int|string $record): void
    {
        // Whoever may not print learns nothing, not even whether the year exists
        $this->onlyWhoeverMayPrint();
        abort_unless(is_string($record) && Str::isUuid($record), 404);
        $this->record = $this->resolveRecord($record);
    }

    /**
     * Asked again in every request the open sheet makes
     */
    public function hydrate(): void
    {
        $this->onlyWhoeverMayPrint();
    }

    public function getTitle(): string
    {
        return AnnualAccountsTexts::text('title', ['year' => $this->year()->label]);
    }

    public function render(): View
    {
        $closing = $this->closing();
        $site = app(SiteBrandingServiceInterface::class)->siteName();
        $previous = $closing instanceof YearAccountsDTO ? app(ClosingServiceInterface::class)->previous($this->year()->id) : null;
        $standing = $closing instanceof YearAccountsDTO ? AnnualAccountsTexts::standing($closing->year) : null;
        /** @var view-string $view */
        $view = $this->view;

        return view($view, [
            'closing' => $closing,
            'facts' => $closing instanceof YearAccountsDTO ? AnnualAccountsTexts::facts($closing, $this->year()->annualAccounts()->first(), $previous) : [],
            'previous' => $previous?->accounts,
            'standing' => $standing,
            'site' => $site,
            'title' => $this->getTitle(),
            'backUrl' => FiscalYearResource::getUrl('closing', ['record' => $this->year()]),
            'impersonation' => $this->impersonationNotice(),
        ])->layout('treasury::filament.print-layout', [
            'title' => $this->getTitle().' · '.$site,
            'running' => implode(' · ', array_filter([$site, $this->getTitle(), $standing === null ? null : AnnualAccountsTexts::text('running.'.$standing)])),
        ]);
    }

    private function onlyWhoeverMayPrint(): void
    {
        abort_unless(Gate::allows('exportAny', TreasuryFiscalYearModel::class), 403);
    }

    /**
     * Null when what they were closed with, or the year they start from, cannot be read
     */
    private function closing(): ?YearAccountsDTO
    {
        try {
            return app(ClosingServiceInterface::class)->show($this->year()->id);
        } catch (AnnualAccountsUnavailableException) {
            return null;
        }
    }

    private function year(): TreasuryFiscalYearModel
    {
        $record = $this->getRecord();

        return $record instanceof TreasuryFiscalYearModel ? $record : abort(404);
    }
}
