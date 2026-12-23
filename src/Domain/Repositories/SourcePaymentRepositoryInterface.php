<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use App\Domain\Payments\PaymentNotice;
use Modules\Treasury\Domain\Entities\SourcePayment;

/**
 * The payments of other modules the ledger follows, and what was announced of them
 */
interface SourcePaymentRepositoryInterface
{
    public function find(string $id): ?SourcePayment;

    /**
     * The payment, created when it is not there, kept from everybody else until the transaction
     * ends: asked for before asking its source, so nobody writes what they read before another did
     */
    public function lock(string $sourceType, string $sourceId): SourcePayment;

    public function save(SourcePayment $payment): void;

    /**
     * One nothing was ever read of
     */
    public function forget(string $id): void;

    /**
     * Writes down what was announced, before anything is asked
     */
    public function note(string $sourceType, string $sourceId, PaymentNotice $notice): void;

    /**
     * What is written down of a payment
     *
     * @return array<string, PaymentNotice> by the id of its row
     */
    public function noted(string $sourceType, string $sourceId): array;

    /**
     * Only those rows: one written meanwhile has its own turn
     *
     * @param  list<string>  $ids
     */
    public function forgetNotices(array $ids): void;
}
