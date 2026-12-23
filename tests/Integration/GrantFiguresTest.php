<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class GrantFiguresTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_it_tells_what_came_in_was_spent_and_given_back_year_by_year(): void
    {
        $this->travelTo('2026-06-15 10:00:00');
        $year = $this->firstYear('2025-01-01');
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $untouched = $this->aGrant($grant->activityId, reference: '2026/99');
        $category = $this->usual('Subvenciones de la actividad');

        $this->anEntry(EntryKind::Income, 60_000, '2025-02-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Received, 60_000)]);
        $spent = $this->anEntry(cents: 90_000, on: '2025-03-01', grants: [$this->share($grant, GrantShareKind::Spent, 70_000)]);
        $this->approved($year);
        $this->anEntry(EntryKind::Income, 50_000, '2026-02-01', categoryId: $category, grants: [$this->share($grant, GrantShareKind::Received, 40_000)]);
        $this->anEntry(cents: 5_000, grants: [$this->share($grant, GrantShareKind::Repaid, 5_000)]);
        $this->reverse($spent->id, new ReversalDataDTO(new DateTimeImmutable('2026-03-01'), Money::fromCents(90_000), 'Contraasiento', 'Devuelto'));

        $figures = app(GrantFiguresInterface::class);
        $this->assertSame([[60_000, 70_000, 0]], array_values(array_map($this->cents(...), $figures->ofYear($year->id))));
        $this->assertSame([[40_000, -70_000, 5_000]], array_values(array_map($this->cents(...), $figures->ofYear($next->id))));
        $this->assertSame([[60_000, 70_000, 0]], array_values(array_map($this->cents(...), $figures->untilYear($year->id))));
        $this->assertSame([$grant->id => [100_000, 0, 5_000]], array_map($this->cents(...), $figures->untilYear($next->id)));

        $now = $figures->of($grant->id);
        $this->assertSame([[100_000, 0, 5_000], 0, 95_000], [$this->cents($now), $now->pending()?->cents, $now->left()->cents]);
        $this->assertSame([0, 0, 0], $this->cents($figures->of($untouched->id)));
        $this->assertSame(100_000, $figures->of($untouched->id)->pending()?->cents);
    }

    public function test_one_that_is_not_granted_any_more_has_nothing_granted_nor_pending(): void
    {
        $grant = $this->aGrant();
        $figures = app(GrantFiguresInterface::class);

        foreach ([GrantStatus::Rejected, GrantStatus::Requested] as $status) {
            $this->editGrant($grant->id, $this->grantData($grant->activityId, $status, ['granted' => Money::fromCents(100_000)]));
            $now = $figures->of($grant->id);

            $this->assertDatabaseHas('treasury_grants', ['id' => $grant->id, 'granted_cents' => 100_000]);
            $this->assertSame([null, null], [$now->granted, $now->pending()]);
        }

        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
        $this->assertSame(100_000, $figures->of($grant->id)->granted?->cents);
    }

    public function test_what_is_spent_before_it_comes_in_leaves_nothing_over(): void
    {
        $figures = new GrantFiguresDTO(Money::fromCents(1_000), Money::fromCents(200), Money::fromCents(900), Money::zero());

        $this->assertSame([0, -700, 800], [$figures->left()->cents, $figures->balance()->cents, $figures->pending()?->cents]);
        $this->assertSame(0, (new GrantFiguresDTO(Money::fromCents(100), Money::fromCents(200), Money::zero(), Money::zero()))->pending()?->cents);
        $this->assertNotInstanceOf(Money::class, (new GrantFiguresDTO(null, Money::zero(), Money::zero(), Money::zero()))->pending());
    }

    /**
     * @return array{int, int, int}
     */
    private function cents(GrantFiguresDTO $figures): array
    {
        return [$figures->received->cents, $figures->spent->cents, $figures->repaid->cents];
    }
}
