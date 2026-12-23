<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use LogicException;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * The page that writes the draft of a budget, the same for a fiscal year and for an activity. Its
 * record is the one the budget is of.
 *
 * @phpstan-require-extends EditRecord
 */
trait EditsBudgetDraft
{
    use TellsWhenGone;

    /** The draft the form was filled with: the service refuses to save over another one */
    #[Locked]
    public string $read = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless(BudgetActions::takesChanges($this->budgeted()), 404);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(BudgetForm::sections());
    }

    /**
     * About the person alone, also when saving: what the budget still takes is for the service to
     * say, rather than an error page
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('draft', TreasuryBudgetModel::class), 403);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $draft = app(BudgetRepositoryInterface::class)->draftOf(BudgetActions::owner($this->budgeted()));
        abort_unless($draft instanceof Budget, 404);
        $this->read = app(BudgetServiceInterface::class)->fingerprint($draft);

        return BudgetForm::fill($draft);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $this->refuseWhatIsLost($data);
            app(BudgetServiceInterface::class)->saveDraft(BudgetActions::owner($this->budgeted()), BudgetForm::read($data), $this->read, EntryActions::actor());
        } catch (BudgetRefusedException $refused) {
            // About the whole page, not about any field
            EntryActions::tell(BudgetActions::refusal($refused->reason));

            throw new Halt($refused->getMessage(), $refused->getCode(), $refused);
        } catch (ActivityNotFoundException|FiscalYearNotFoundException $gone) {
            // Deleted while this change waited for its turn
            EntryActions::tell(TreasuryTexts::text($this->goneText()));

            throw new Halt($gone->getMessage(), $gone->getCode(), $gone);
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            throw ValidationException::withMessages(['data.'.BudgetForm::AMOUNTS => TreasuryTexts::text('validation.not_saved')]);
        }

        return $record;
    }

    /**
     * Told once and then forgotten: there is no field left to blank it in
     *
     * @param  array<string, mixed>  $data
     *
     * @throws BudgetRefusedException
     */
    private function refuseWhatIsLost(array $data): void
    {
        $lost = BudgetForm::lost($this->data[BudgetForm::AMOUNTS] ?? null, $data);

        foreach ($lost as $categoryId) {
            unset($this->data[BudgetForm::AMOUNTS][$categoryId]);
        }

        if ($lost !== []) {
            throw BudgetRefusedException::because(BudgetRefusal::CategoryUnavailable);
        }
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): string
    {
        return TreasuryTexts::text('budgets.edit.saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    private function budgeted(): TreasuryFiscalYearModel|TreasuryActivityModel
    {
        $record = $this->getRecord();

        return $record instanceof TreasuryFiscalYearModel || $record instanceof TreasuryActivityModel ? $record : throw new LogicException('Only a fiscal year or an activity has a budget');
    }
}
