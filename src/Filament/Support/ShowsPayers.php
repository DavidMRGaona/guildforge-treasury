<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use Illuminate\Support\Collection;
use Modules\Treasury\Application\Services\PayersInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;

/**
 * Who paid each row of a table, asked once per page of it and for whoever looks. It is worked out
 * for each request and never travels to the browser but as what is shown.
 */
trait ShowsPayers
{
    /** @var array<string, PaymentDescriptionDTO> by the id of the row */
    private array $payers = [];

    /** @var array<string, true> the rows already asked for */
    private array $asked = [];

    public function payerOf(TreasuryEntryModel|TreasuryPaymentModel $row): ?PaymentDescriptionDTO
    {
        // A row on its own, as in a dialog, is not of the page
        if (! isset($this->asked[$row->id])) {
            $records = $this->getTableRecords();
            $this->askPayers([$row, ...($records instanceof Collection ? $records->all() : $records->items())]);
        }

        return $this->payers[$row->id] ?? null;
    }

    /**
     * @param  array<mixed>  $rows
     */
    private function askPayers(array $rows): void
    {
        $payments = [];

        foreach ($rows as $row) {
            if ($row instanceof TreasuryEntryModel || $row instanceof TreasuryPaymentModel) {
                $this->asked[$row->id] = true;
                $payment = $row instanceof TreasuryPaymentModel ? $row : $row->payment;

                if ($payment instanceof TreasuryPaymentModel) {
                    $payments[$row->id] = ['type' => $payment->source_type, 'id' => $payment->source_id];
                }
            }
        }

        $this->payers = [...$this->payers, ...app(PayersInterface::class)->of($payments, auth()->user())];
    }
}
