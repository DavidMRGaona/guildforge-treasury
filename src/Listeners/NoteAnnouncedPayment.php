<?php

declare(strict_types=1);

namespace Modules\Treasury\Listeners;

use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Payments\Events\PaymentAnnounced;
use Modules\Treasury\Domain\Repositories\SourcePaymentRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Jobs\SettlePaymentJob;

/**
 * Writes down what another module announces of its payments before anything is asked: not queued, so
 * a queue that loses the job does not lose the notice. The core keeps whatever goes wrong here from
 * the other module, and logs it.
 */
final readonly class NoteAnnouncedPayment
{
    public function __construct(private SourcePaymentRepositoryInterface $payments) {}

    public function handle(PaymentAnnounced $event): void
    {
        $id = ActivityIdentifierRule::stableId($event->paymentId);

        // Of a source nobody follows: once somebody does, all it holds comes in
        if ($id === null || TreasuryPaymentSourceModel::query()->whereKey($event->sourceType)->doesntExist()) {
            return;
        }

        $this->payments->note($event->sourceType, $id, $event->notice);
        SettlePaymentJob::dispatch($event->sourceType, $id);
    }
}
