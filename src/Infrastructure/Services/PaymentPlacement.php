<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Payments\PaymentMethod as PaidBy;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\PlacementDTO;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\PaymentTerms;

/**
 * Where a payment of another module goes in the ledger as things are now
 */
final readonly class PaymentPlacement
{
    public function __construct(
        private FiscalYearRepositoryInterface $years,
        private TreasurySettingsInterface $settings,
        private TimezoneServiceInterface $timezones,
    ) {}

    /**
     * What a payment the core has read says
     */
    public static function termsOf(PaymentDTO $payment): PaymentTerms
    {
        return new PaymentTerms(Money::fromCents($payment->amountCents), new DateTimeImmutable($payment->paidOn), $payment->method, $payment->concept);
    }

    /**
     * @param  string|null  $accountId  the one somebody chose for it; the one of its method otherwise
     */
    public function of(PaymentTerms $terms, ?string $accountId = null): PlacementDTO
    {
        $day = $terms->paidOn->format('Y-m-d');
        $first = $this->years->first();

        if ($first instanceof FiscalYear && $day < $first->startsOn->format('Y-m-d')) {
            return PlacementDTO::beforeStart();
        }

        $year = $this->years->containing($terms->paidOn);
        $accountId ??= $this->accountFor($terms->method);
        $isMoved = $year?->status === FiscalYearStatus::Approved;
        $year = $isMoved ? $this->openYear() : $year;

        return match (true) {
            $terms->amount->cents > Entry::MAX_CENTS => PlacementDTO::waiting(WaitReason::Cap),
            // Calendar days compared as written: today is the display zone's
            $day > $this->timezones->today()->format('Y-m-d') => PlacementDTO::waiting(WaitReason::Day),
            ! $year instanceof FiscalYear => PlacementDTO::waiting($isMoved ? WaitReason::OpenYear : WaitReason::FiscalYear),
            $accountId === null => PlacementDTO::waiting(WaitReason::Account),
            default => PlacementDTO::on($isMoved ? $year->startsOn : $terms->paidOn, $year, $accountId, $isMoved),
        };
    }

    /**
     * Where what does not fit in an approved year goes: the oldest one that takes entries, once it
     * has begun
     */
    public function openYear(): ?FiscalYear
    {
        $year = $this->years->oldestOpen();

        return $year instanceof FiscalYear && $year->startsOn->format('Y-m-d') <= $this->timezones->today()->format('Y-m-d') ? $year : null;
    }

    /**
     * What of() goes by now, whatever the payment: while it is the same one, a payment that has a
     * place goes to the same. Not the day: one of tomorrow waits today and is entered tomorrow.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            array_map(static fn (FiscalYear $year): array => [$year->id, $year->status->value], $this->years->all()),
            $this->openYear()?->id,
            array_map($this->accountFor(...), PaidBy::cases()),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The account the settings give to its method, or the one of those not looked at yet
     */
    public function accountFor(PaidBy $method): ?string
    {
        $settings = $this->settings->current();
        $known = PaymentMethod::of($method);

        return ($known instanceof PaymentMethod ? $settings->accountFor($known) : null) ?? $settings->unclassifiedAccountId;
    }
}
