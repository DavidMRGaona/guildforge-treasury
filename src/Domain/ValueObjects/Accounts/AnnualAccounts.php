<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use DateTimeImmutable;
use JsonException;
use Modules\Treasury\Domain\ValueObjects\Money;
use UnexpectedValueException;

/**
 * The accounts of a fiscal year, as they are shown before closing it and kept once closed. They hold
 * every name and figure they need: what is stored is read back without asking the catalogues, so what
 * a general assembly approves never changes. `FORMAT` says how they are written; whoever changes that
 * raises it and still reads the ones before.
 */
final readonly class AnnualAccounts
{
    public const int FORMAT = 2;

    /** The first one, without what there was of each grant before the first year (GrantOutcome::$already and $spentBefore) */
    private const int WITHOUT_BEFORE = 1;

    /**
     * @param  string  $year  its label
     * @param  list<ActivityOutcome>  $activities  every one there has been anything of until then
     * @param  list<GrantOutcome>  $grants
     * @param  list<CheckedBalance>  $checks
     * @param  list<BalanceItem>  $opening  what there was when the first year started; none in any other,
     *                                      which starts from the balance sheet of the one before
     */
    public function __construct(
        public string $year,
        public DateTimeImmutable $startsOn,
        public DateTimeImmutable $endsOn,
        public IncomeStatement $result,
        public BalanceSheet $balance,
        public BudgetOutcome $budget,
        public array $activities,
        public array $grants,
        public array $checks,
        public PublicFunding $publicFunding,
        public array $opening = [],
    ) {}

    /**
     * The first year as it started, with its social fund
     */
    public function openingBalance(): BalanceSheet
    {
        return new BalanceSheet($this->opening, $this->balance->socialFund, Money::zero(), Money::zero());
    }

    /**
     * What tells whether anything in them is another thing since they were read
     *
     * @throws JsonException
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->toJson());
    }

    /**
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'year' => ['label' => $this->year, 'starts_on' => $this->startsOn->format('Y-m-d'), 'ends_on' => $this->endsOn->format('Y-m-d')],
            'result' => $this->result->toArray(),
            'balance' => $this->balance->toArray(),
            'budget' => $this->budget->toArray(),
            'activities' => array_map(static fn (ActivityOutcome $activity): array => $activity->toArray(), $this->activities),
            'grants' => array_map(static fn (GrantOutcome $grant): array => $grant->toArray(), $this->grants),
            'checks' => array_map(static fn (CheckedBalance $check): array => $check->toArray(), $this->checks),
            'public_funding' => $this->publicFunding->toArray(),
            'opening' => array_map(static fn (BalanceItem $item): array => $item->toArray(), $this->opening),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @throws JsonException when it is no JSON
     * @throws UnexpectedValueException when it does not say what it should, or was written in a format this version does not know
     */
    public static function fromJson(string $json): self
    {
        $stored = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $data = new StoredFigures(is_array($stored) ? $stored : []);

        $format = $data->number('format');

        if (! in_array($format, [self::WITHOUT_BEFORE, self::FORMAT], true)) {
            throw new UnexpectedValueException('The stored accounts are in a format this version does not know');
        }

        $year = $data->part('year');

        return new self(
            $year->text('label'),
            new DateTimeImmutable($year->text('starts_on')),
            new DateTimeImmutable($year->text('ends_on')),
            new IncomeStatement($data->each('result', CategoryResult::fromArray(...))),
            BalanceSheet::fromArray($data->part('balance')),
            BudgetOutcome::fromArray($data->part('budget')),
            $data->each('activities', ActivityOutcome::fromArray(...)),
            $data->each('grants', static fn (StoredFigures $grant): GrantOutcome => GrantOutcome::fromArray($grant, $format !== self::WITHOUT_BEFORE)),
            $data->each('checks', CheckedBalance::fromArray(...)),
            PublicFunding::fromArray($data->part('public_funding')),
            $data->each('opening', BalanceItem::fromArray(...)),
        );
    }

    /**
     * What a grant had been income of until then; null when they say nothing of it
     */
    public function grant(string $grantId): ?GrantOutcome
    {
        return array_find($this->grants, static fn (GrantOutcome $grant): bool => $grant->grantId === $grantId);
    }
}
