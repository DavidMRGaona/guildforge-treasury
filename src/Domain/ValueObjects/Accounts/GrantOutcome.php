<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * How a grant stood when a year was closed: what the grant said then, what moved in the year and how
 * it counts
 */
final readonly class GrantOutcome
{
    /**
     * @param  string  $activity  the name of its activity then
     * @param  Money  $received  in the year, as the three that follow; what was before the first year is in none
     * @param  Money  $spent  what was paid, and what was left to be paid when it ended less what was when it started
     * @param  Money  $income  what it is income of in the year
     * @param  Money  $earnedBefore  what the accounts of the year before said it had been
     * @param  Money  $earned  what it has been income of until then: the accounts of the next year start from it
     * @param  Money  $position  what is to be collected when above zero, what is owed when below
     * @param  Money  $already  what the opening of the first year counted of it, which $earned has
     * @param  Money  $spentBefore  what had been spent of it before that year, which $spentUntil has not. Both are here to tell whether
     *                              somebody corrected them since
     * @param  GrantRemainder|null  $remainder  only while they are worked out: a copy does not keep it
     */
    public function __construct(
        public string $grantId,
        public string $granter,
        public string $reference,
        public string $activity,
        public GrantStatus $status,
        public ?Money $granted,
        public ?DateTimeImmutable $grantedOn,
        public Money $received,
        public Money $spent,
        public Money $repaid,
        public Money $receivedUntil,
        public Money $spentUntil,
        public Money $repaidUntil,
        public Money $income,
        public Money $earnedBefore,
        public Money $earned,
        public Money $position,
        public Money $already,
        public Money $spentBefore,
        public ?GrantRemainder $remainder = null,
    ) {}

    /**
     * What it is called in lists, as Grant::label()
     */
    public function label(): string
    {
        return Grant::labelOf($this->granter, $this->reference);
    }

    /**
     * Whether there is money that came in left over of it, closed, and the accounts of the year have it:
     * as income, or because what it was to pay for was given up. What had counted in an earlier year
     * does not count again when somebody changes what the grant says, and what is still to come in is
     * no money yet.
     */
    public function leavesMoneyInYear(): bool
    {
        return $this->remainder instanceof GrantRemainder
            && $this->remainder->letGoInYear->isPositive()
            && $this->remainder->left()->counts->isPositive()
            && ($this->income->isPositive() || $this->spent->isNegative());
    }

    /**
     * What had been let go of it by then. A copy does not say it: it is what would be owed if it had
     * been open, less what the copy says that is owed.
     *
     * @param  Money  $lost  what the opening had to be collected and had been lost by then
     * @param  Money  $toPay  what it had to be paid and giving it back had settled a part of, still pending then
     */
    public function letGo(Money $lost, Money $toPay): Money
    {
        if ($this->status !== GrantStatus::Closed) {
            return Money::zero();
        }

        if ($this->remainder instanceof GrantRemainder) {
            return $this->remainder->letGo;
        }

        $received = $this->earned->minus($this->position)->plus($this->repaidUntil);
        $open = new GrantRecognition(
            granted: $this->granted ?? Money::zero(), isGrantedByThen: true, isClosed: false,
            received: $received, spent: $this->spentUntil->plus($this->spentBefore), repaid: $this->repaidUntil,
            receivedInYear: $this->received, repaidInYear: $this->repaid,
            receivedInAll: $received->minus($lost), repaidInAll: $this->repaidUntil, spentInAll: $this->spentUntil->plus($this->spentBefore),
            earnedBefore: $this->earnedBefore, already: $this->already, lost: $lost, lostInAll: $lost, givenBack: new OpeningGivenBack($toPay),
        );

        return Money::fromCents(max(0, min(0, $this->position->cents) - $open->position()->cents));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'grant_id' => $this->grantId, 'granter' => $this->granter, 'reference' => $this->reference, 'activity' => $this->activity, 'status' => $this->status->value,
            'granted_cents' => $this->granted?->cents, 'granted_on' => $this->grantedOn?->format('Y-m-d'),
            'received_cents' => $this->received->cents, 'spent_cents' => $this->spent->cents, 'repaid_cents' => $this->repaid->cents,
            'received_until_cents' => $this->receivedUntil->cents, 'spent_until_cents' => $this->spentUntil->cents, 'repaid_until_cents' => $this->repaidUntil->cents,
            'income_cents' => $this->income->cents, 'earned_before_cents' => $this->earnedBefore->cents, 'earned_cents' => $this->earned->cents, 'position_cents' => $this->position->cents,
            'already_cents' => $this->already->cents, 'spent_before_cents' => $this->spentBefore->cents,
        ];
    }

    /**
     * @param  bool  $saysBefore  whether they were written by a version that says what there was before the first year
     */
    public static function fromArray(StoredFigures $data, bool $saysBefore = true): self
    {
        $on = $data->textOrNull('granted_on');

        return new self(
            $data->text('grant_id'), $data->text('granter'), $data->text('reference'), $data->text('activity'), GrantStatus::from($data->text('status')),
            $data->moneyOrNull('granted_cents'), $on === null ? null : new DateTimeImmutable($on),
            $data->money('received_cents'), $data->money('spent_cents'), $data->money('repaid_cents'),
            $data->money('received_until_cents'), $data->money('spent_until_cents'), $data->money('repaid_until_cents'),
            $data->money('income_cents'), $data->money('earned_before_cents'), $data->money('earned_cents'), $data->money('position_cents'),
            $saysBefore ? $data->money('already_cents') : Money::zero(), $saysBefore ? $data->money('spent_before_cents') : Money::zero(),
        );
    }
}
