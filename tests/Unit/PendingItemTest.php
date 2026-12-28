<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PendingItemTest extends TestCase
{
    public function test_what_settles_it_and_what_it_counts_as_go_with_its_direction(): void
    {
        [$in, $out] = [PendingDirection::Receivable, PendingDirection::Payable];

        $this->assertSame([EntryKind::Income, EntryKind::Expense], [$in->settledBy(), $out->settledBy()]);
        $this->assertSame([CategoryType::Income, CategoryType::Expense], [$in->categoryType(), $out->categoryType()]);
        // Given up, it is the other way round: what will not be collected is a loss
        $this->assertSame([CategoryType::Expense, CategoryType::Income], [$in->writtenOffTo(), $out->writtenOffTo()]);
    }

    public function test_what_the_opening_had_to_be_collected_may_be_of_a_grant(): void
    {
        $this->assertSame('grant', $this->item(['origin' => PendingOrigin::Opening, 'direction' => PendingDirection::Receivable, 'categoryId' => null, 'grantId' => 'grant'])->grantId);
    }

    public function test_what_was_left_of_a_grant_is_settled_only_by_what_is_of_it(): void
    {
        $left = $this->item(['origin' => PendingOrigin::Opening, 'categoryId' => null, 'grantId' => 'grant']);
        $shares = new GrantShareList([new GrantShare('grant', GrantShareKind::Repaid, Money::fromCents(3_000)), new GrantShare('other', GrantShareKind::Spent, Money::fromCents(2_000))]);
        $worth = static fn (PendingItem $pending, GrantShareList $grants = new GrantShareList): int => $pending->worthOf(Money::fromCents(5_500), $grants)->cents;

        $this->assertTrue($left->isLeftOfAGrant());
        $this->assertSame([3_000, 0], [$worth($left, $shares), $worth($left)]);

        // A bill, what a closing leaves of a grant and what is to be collected are settled with all the entry is
        foreach ([
            $this->item(['origin' => PendingOrigin::Opening, 'categoryId' => null]),
            $this->item(['grantId' => 'grant']),
            $this->item(['origin' => PendingOrigin::Opening, 'direction' => PendingDirection::Receivable, 'categoryId' => null, 'grantId' => 'grant']),
        ] as $pending) {
            $this->assertFalse($pending->isLeftOfAGrant());
            $this->assertSame(5_500, $worth($pending, $shares));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function impossible(): array
    {
        return [
            'nothing' => [['amount' => 0]],
            'no concept' => [['concept' => ' ']],
            'of a closing with no category' => [['categoryId' => null]],
            'to be collected of a grant' => [['direction' => PendingDirection::Receivable, 'grantId' => 'grant']],
            'of the opening with a category' => [['origin' => PendingOrigin::Opening]],
            'of the opening for an activity' => [['origin' => PendingOrigin::Opening, 'categoryId' => null, 'activityId' => 'conference']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('impossible')]
    public function test_it_is_refused_when_something_in_it_makes_no_sense(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->item($data);
    }

    public function test_it_tells_what_changed_since_it_was_read(): void
    {
        $before = $this->item();
        $after = $this->item(['concept' => 'Luz de diciembre', 'amount' => 9_500, 'grantId' => 'grant']);
        $names = ['bills' => 'Suministros', 'grant' => 'Ayuntamiento · 2026/14'];

        $this->assertNotSame($before->fingerprint(), $after->fingerprint());
        $this->assertSame($before->fingerprint(), $this->item()->fingerprint());
        $this->assertEquals([
            new FieldChange('concept', 'Luz', 'Luz de diciembre'),
            new FieldChange('amount', '9000', '9500'),
            new FieldChange('grant', null, 'Ayuntamiento · 2026/14'),
        ], $before->changesTo($after, $names));
        $this->assertEquals([
            new FieldChange('pending_kind', 'payable', null),
            new FieldChange('concept', 'Luz', null),
            new FieldChange('amount', '9000', null),
            new FieldChange('category', 'Suministros', null),
        ], $before->changesTo(null, $names));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function item(array $data = []): PendingItem
    {
        $data = [...['origin' => PendingOrigin::Closing, 'direction' => PendingDirection::Payable, 'concept' => 'Luz', 'amount' => 9_000, 'categoryId' => 'bills', 'activityId' => null, 'grantId' => null], ...$data];

        return new PendingItem(
            new Pending('pending', $data['direction'], $data['concept'], Money::fromCents($data['amount'])),
            'year',
            $data['origin'],
            $data['categoryId'],
            $data['activityId'],
            $data['grantId'],
        );
    }
}
