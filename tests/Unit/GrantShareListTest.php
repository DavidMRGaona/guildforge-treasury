<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ReversalOptionsDTO;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GrantShareListTest extends TestCase
{
    public function test_a_share_is_above_zero(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new GrantShare('a', GrantShareKind::Spent, Money::zero());
    }

    public function test_each_grant_has_one_share(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->shares(['a' => 100], ['a' => 200]);
    }

    public function test_changes_are_told_by_grant_whatever_their_order(): void
    {
        $before = $this->shares(['a' => 100, 'b' => 200]);

        $this->assertSame(300, $before->total()->cents);
        $this->assertTrue($before->sameAs($this->shares(['b' => 200, 'a' => 100])));
        $this->assertEquals([
            new FieldChange('grant_spent', '100', '150', 'Ayuntamiento'),
            new FieldChange('grant_spent', '200', null, 'Diputación'),
            new FieldChange('grant_repaid', null, '50', 'Diputación'),
        ], $before->changesTo(new GrantShareList([
            new GrantShare('a', GrantShareKind::Spent, Money::fromCents(150)),
            new GrantShare('b', GrantShareKind::Repaid, Money::fromCents(50)),
        ]), ['a' => 'Ayuntamiento', 'b' => 'Diputación']));
    }

    /**
     * What undoing a part of an entry proposes for each grant: in proportion, and never leaving more
     * shared than is left of the entry
     *
     * @param  array<string, int>  $left
     * @param  array<string, int>  $expected
     */
    #[DataProvider('proposals')]
    public function test_a_part_undoes_each_share_in_proportion(int $of, array $left, int $undone, array $expected): void
    {
        $day = new DateTimeImmutable('2026-01-01');
        $options = new ReversalOptionsDTO(Money::fromCents($of), $day, $day, $this->shares($left));
        $proposal = array_map(static fn (GrantShare $share): int => $share->amount->cents, $options->proposal(Money::fromCents($undone))->byGrant());

        $this->assertSame($expected, $proposal);
        $this->assertLessThanOrEqual($undone, array_sum($proposal));
        $this->assertLessThanOrEqual($of - min($undone, $of), array_sum($left) - array_sum($proposal));
    }

    /**
     * @return array<string, array{int, array<string, int>, int, array<string, int>}>
     */
    public static function proposals(): array
    {
        return [
            'nothing shared' => [1_000, [], 300, []],
            'the whole entry' => [1_000, ['a' => 600, 'b' => 300], 1_000, ['a' => 600, 'b' => 300]],
            'half of it' => [1_000, ['a' => 600], 500, ['a' => 300]],
            'cents that do not divide' => [100, ['a' => 33, 'b' => 33, 'c' => 34], 50, ['a' => 17, 'b' => 16, 'c' => 17]],
            'too little for a cent' => [1_000, ['a' => 10], 1, []],
            'more than there is' => [1_000, ['a' => 600], 5_000, ['a' => 600]],
        ];
    }

    /**
     * @param  array<string, int>  ...$cents
     */
    private function shares(array ...$cents): GrantShareList
    {
        $shares = [];
        foreach ($cents as $some) {
            foreach ($some as $grantId => $amount) {
                $shares[] = new GrantShare($grantId, GrantShareKind::Spent, Money::fromCents($amount));
            }
        }

        return new GrantShareList($shares);
    }
}
