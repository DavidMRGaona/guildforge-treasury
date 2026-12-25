<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Filament\Support\SavesOpening;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * Opens the first fiscal year with what the association had and owed. Without an account there is
 * nothing to ask, so whoever has none is sent to add them first.
 */
final class OpenFirstFiscalYear extends CreateRecord
{
    use HasKnowledgeGuideAction;
    use SavesOpening;

    protected static string $resource = FiscalYearResource::class;

    protected static bool $canCreateAnother = false;

    public function mount(): void
    {
        parent::mount();

        if (app(FiscalYearServiceInterface::class)->hasYears()) {
            $this->sayItIsOpened();
            $this->redirect(FiscalYearResource::getUrl());

            return;
        }

        if (app(OpeningServiceInterface::class)->accounts() === []) {
            Notification::make()
                ->warning()
                ->title(TreasuryTexts::text('years.open_first.accounts_first'))
                ->body(TreasuryTexts::text('years.open_first.accounts_first_body'))
                ->send();

            $this->redirect(TreasuryAccountResource::getUrl('create'));
        }
    }

    /**
     * About the person alone: when somebody opened the first year meanwhile, the page and the
     * service say so, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('create', TreasuryFiscalYearModel::class), 403);
    }

    /**
     * Said before anything is checked: with a first year there is no day left to choose, and an
     * error on that field would not say why. The service checks it again under the lock.
     */
    protected function beforeValidate(): void
    {
        if (app(FiscalYearServiceInterface::class)->hasYears()) {
            $this->sayItIsOpened();

            throw new Halt;
        }
    }

    private function sayItIsOpened(): void
    {
        Notification::make()->warning()->title(FiscalYearActions::refusal(FiscalYearRefusal::AlreadyStarted))->send();
    }

    public function getTitle(): string
    {
        return TreasuryTexts::text('years.open_first.label');
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(TreasuryTexts::text('years.open_first.submit'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $startsOn = $data['starts_on'] ?? null;
        $year = $this->saveOpening($data, static fn (Opening $opening, ?string $actorId): FiscalYear => app(OpeningServiceInterface::class)->openFirstYear(
            is_string($startsOn) ? $startsOn : '',
            $opening,
            $actorId,
        ));

        return TreasuryFiscalYearModel::query()->findOrFail($year->id);
    }

    protected function getCreatedNotificationTitle(): string
    {
        return TreasuryTexts::text('years.open_first.done');
    }

    protected function getRedirectUrl(): string
    {
        return FiscalYearResource::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]);
    }
}
