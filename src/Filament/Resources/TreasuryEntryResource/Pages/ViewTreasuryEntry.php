<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Treasury\Application\Services\PayersInterface;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;

/**
 * An entry with its vouchers, whether its year still takes changes or not
 */
final class ViewTreasuryEntry extends ViewRecord
{
    use HasKnowledgeGuideAction;
    use TellsWhenGone;

    protected static string $resource = TreasuryEntryResource::class;

    /** Asked once per request */
    private ?PaymentDescriptionDTO $payer = null;

    public function getTitle(): string
    {
        return TreasuryTexts::text('entries.view_title');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            EntryActions::vouchers(),
            EntryActions::reverse(),
            PaymentActions::keep(),
            PaymentActions::annul(),
            ChangeHistory::entry(),
            EntryActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.ledger')]),
        ];
    }

    /**
     * Who paid it, for whoever looks: its source says it, and nothing here keeps it
     */
    public function payer(): ?PaymentDescriptionDTO
    {
        $record = $this->getRecord();
        $payment = $record instanceof TreasuryEntryModel ? $record->payment : null;

        return $payment instanceof TreasuryPaymentModel
            ? $this->payer ??= app(PayersInterface::class)->of(['it' => ['type' => $payment->source_type, 'id' => $payment->source_id]], auth()->user())['it'] ?? null
            : null;
    }

    protected function goneText(): string
    {
        return 'entries.gone';
    }
}
