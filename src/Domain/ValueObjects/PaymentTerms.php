<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use App\Domain\Payments\PaymentMethod;
use DateTimeImmutable;

/**
 * What a source says of a payment: how much, when, how and what for. Never who paid it.
 */
final readonly class PaymentTerms
{
    /** @param  DateTimeImmutable  $paidOn  a calendar day */
    public function __construct(
        public Money $amount,
        public DateTimeImmutable $paidOn,
        public PaymentMethod $method,
        public string $concept,
    ) {}

    public function equals(self $other): bool
    {
        return $this->amount->cents === $other->amount->cents
            && $this->isOfDay($other)
            && $this->method === $other->method
            && $this->concept === $other->concept;
    }

    public function isOfDay(self $other): bool
    {
        return $this->paidOn->format('Y-m-d') === $other->paidOn->format('Y-m-d');
    }

    /**
     * What an entry does not say when it stays as it is, for its history
     *
     * @return list<FieldChange>
     */
    public function changesTo(self $after): array
    {
        return FieldChange::real([
            new FieldChange('source_amount', (string) $this->amount->cents, (string) $after->amount->cents),
            new FieldChange('source_paid_on', $this->paidOn->format('Y-m-d'), $after->paidOn->format('Y-m-d')),
            new FieldChange('source_method', $this->method->value, $after->method->value),
            new FieldChange('source_concept', $this->concept, $after->concept),
        ]);
    }
}
