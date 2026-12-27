<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Public or private money given for one activity, which has to be spent on it, in time, and
 * justified. The budget of the activity is the one it is justified against.
 */
final readonly class Grant
{
    public const int GRANTER_MAX_LENGTH = 150;

    public const int REFERENCE_MAX_LENGTH = 120;

    public const int PURPOSE_MAX_LENGTH = 1000;

    public const int REPORT_MAX_LENGTH = 20_000;

    public const int NOTES_MAX_LENGTH = 1000;

    public string $granter;

    public string $reference;

    public ?string $purpose;

    public ?string $report;

    public ?string $notes;

    /**
     * @param  string  $granter  who gives it
     * @param  string  $reference  the call it is of, or its file number
     * @param  DateTimeImmutable|null  $runsFrom  since when what it pays for may be done
     * @param  DateTimeImmutable|null  $runsUntil  until when
     * @param  DateTimeImmutable|null  $justifyBy  the last day to justify it, and to have paid what it pays for
     * @param  string|null  $report  «memoria de actuación»: what was done and what came of it
     * @param  GrantBefore  $before  what there was of it before the first fiscal year; only of one that was granted
     *
     * @throws InvalidArgumentException when a text is missing or too long, an amount is not above
     *                                  zero, it was granted without saying how much and when, there was
     *                                  something before of one that was not, or it ends before it starts
     */
    public function __construct(
        public string $id,
        string $granter,
        string $reference,
        public string $activityId,
        public GrantStatus $status,
        ?string $purpose = null,
        public ?Money $requested = null,
        public ?Money $granted = null,
        public ?DateTimeImmutable $grantedOn = null,
        public ?DateTimeImmutable $runsFrom = null,
        public ?DateTimeImmutable $runsUntil = null,
        public ?DateTimeImmutable $justifyBy = null,
        ?string $report = null,
        ?string $notes = null,
        public GrantBefore $before = new GrantBefore,
    ) {
        $this->granter = $this->text($granter, self::GRANTER_MAX_LENGTH) ?? throw new InvalidArgumentException('Somebody gives a grant');
        $this->reference = $this->text($reference, self::REFERENCE_MAX_LENGTH) ?? throw new InvalidArgumentException('A grant says which call it is of');
        $this->purpose = $this->text($purpose, self::PURPOSE_MAX_LENGTH);
        $this->report = $this->text($report, self::REPORT_MAX_LENGTH);
        $this->notes = $this->text($notes, self::NOTES_MAX_LENGTH);

        foreach ([$requested, $granted] as $amount) {
            if ($amount instanceof Money && (! $amount->isPositive() || ! $amount->isWithinCap())) {
                throw new InvalidArgumentException('What is asked for or granted is above zero and up to the cap');
            }
        }

        if ($status->wasGranted() && (! $granted instanceof Money || ! $grantedOn instanceof DateTimeImmutable)) {
            throw new InvalidArgumentException('What is granted says how much and when');
        }

        if (! $status->wasGranted() && ! $before->isNothing()) {
            throw new InvalidArgumentException('Nothing comes in of what nobody granted');
        }

        if ($runsFrom instanceof DateTimeImmutable && $runsUntil instanceof DateTimeImmutable && $runsUntil < $runsFrom) {
            throw new InvalidArgumentException('What a grant pays for does not end before it starts');
        }
    }

    /**
     * What it is called in lists and in the history
     */
    public function label(): string
    {
        return self::labelOf($this->granter, $this->reference);
    }

    public static function labelOf(string $granter, string $reference): string
    {
        return $granter.' · '.$reference;
    }

    /**
     * As it is, without what there was before the first fiscal year
     */
    public function withoutBefore(): self
    {
        return clone ($this, ['before' => new GrantBefore]);
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([
            $this->granter, $this->reference, $this->purpose, $this->activityId, $this->status->value, $this->requested?->cents, $this->granted?->cents,
            $this->day($this->grantedOn), $this->day($this->runsFrom), $this->day($this->runsUntil), $this->day($this->justifyBy), $this->report, $this->notes, $this->before->state(),
        ]));
    }

    /**
     * What changes from this grant to another; to none when it is deleted
     *
     * @param  array<string, string>  $names  of activities and pendings, by id
     * @return list<FieldChange>
     */
    public function changesTo(?self $after, array $names): array
    {
        $cents = static fn (?Money $amount): ?string => $amount instanceof Money ? (string) $amount->cents : null;

        return [...FieldChange::real([
            new FieldChange('granter', $this->granter, $after?->granter),
            new FieldChange('reference', $this->reference, $after?->reference),
            new FieldChange('purpose', $this->purpose, $after?->purpose),
            new FieldChange('activity', $names[$this->activityId] ?? null, $after instanceof self ? $names[$after->activityId] ?? null : null),
            new FieldChange('grant_status', $this->status->value, $after?->status->value),
            new FieldChange('requested_amount', $cents($this->requested), $cents($after?->requested)),
            new FieldChange('granted_amount', $cents($this->granted), $cents($after?->granted)),
            new FieldChange('granted_on', $this->day($this->grantedOn), $this->day($after?->grantedOn)),
            new FieldChange('runs_from', $this->day($this->runsFrom), $this->day($after?->runsFrom)),
            new FieldChange('runs_until', $this->day($this->runsUntil), $this->day($after?->runsUntil)),
            new FieldChange('justify_by', $this->day($this->justifyBy), $this->day($after?->justifyBy)),
            new FieldChange('report', $this->report, $after?->report),
            new FieldChange('notes', $this->notes, $after?->notes),
        ]), ...$this->before->changesTo($after->before ?? new GrantBefore, $names)];
    }

    private function day(?DateTimeImmutable $day): ?string
    {
        return $day?->format('Y-m-d');
    }

    /**
     * Without surrounding spaces; blank is none
     */
    private function text(?string $text, int $maxLength): ?string
    {
        $text = CatalogueName::normalise((string) $text);

        if (mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException('A text of a grant is longer than it may be');
        }

        return $text === '' ? null : $text;
    }
}
