<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\Enums\SettingsRefusal;

/**
 * What the treasury settings page holds: the month fiscal years start in, the account each payment
 * method goes to and «Pendiente de clasificar», where any other payment waits
 */
final readonly class TreasurySettings
{
    /** @var array<string, string|null> payment method => account id */
    private array $paymentAccounts;

    /**
     * @param  array<array-key, mixed>  $paymentAccounts  payment method => account id, or nothing
     */
    public function __construct(
        public StartMonth $startMonth,
        array $paymentAccounts,
        public ?string $unclassifiedAccountId,
    ) {
        $accounts = [];

        foreach (PaymentMethod::cases() as $method) {
            $accounts[$method->value] = self::id($paymentAccounts[$method->value] ?? null);
        }

        $this->paymentAccounts = $accounts;
    }

    /**
     * What cannot be read takes its default: January and no account
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fromStored(array $stored): self
    {
        $month = filter_var($stored['fiscal_year_start_month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
        $accounts = $stored['payment_accounts'] ?? null;

        return new self(
            StartMonth::of(is_int($month) ? $month : StartMonth::DEFAULT),
            is_array($accounts) ? $accounts : [],
            self::id($stored['unclassified_account'] ?? null),
        );
    }

    /**
     * @return array{fiscal_year_start_month: int, payment_accounts: array<string, string|null>, unclassified_account: string|null}
     */
    public function toStored(): array
    {
        return [
            'fiscal_year_start_month' => $this->startMonth->value,
            'payment_accounts' => $this->paymentAccounts,
            'unclassified_account' => $this->unclassifiedAccountId,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toStored() === $other->toStored();
    }

    public function accountFor(PaymentMethod $method): ?string
    {
        return $this->paymentAccounts[$method->value];
    }

    /**
     * Every account it names, once each
     *
     * @return list<string>
     */
    public function accountIds(): array
    {
        return array_values(array_unique(array_filter(
            [...array_values($this->paymentAccounts), $this->unclassifiedAccountId],
            static fn (?string $id): bool => $id !== null,
        )));
    }

    public function uses(string $accountId): bool
    {
        return in_array($accountId, $this->accountIds(), true);
    }

    /**
     * Why these values make no sense together, if they do not: with a payment method's own account
     * as «Pendiente de clasificar», every payment by that method would look unclassified
     */
    public function refusal(): ?SettingsRefusal
    {
        return $this->unclassifiedAccountId !== null && in_array($this->unclassifiedAccountId, $this->paymentAccounts, true)
            ? SettingsRefusal::UnclassifiedAccountShared
            : null;
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
