<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Enums\NameRemovalRefusal;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * Somebody writes in the treasury while a name goes from it, on two connections of PostgreSQL
 */
final class SimultaneousNameRemovalTest extends ModuleTestCase
{
    use CreatesTreasury;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_nobody_writes_in_the_ledger_until_it_is_gone(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $this->firstYear();
            $category = $this->aCategory()->id;
            $this->anEntry(categoryId: $category, concept: 'Regalo a Ana García');
            $account = $this->anAccount('Otra')->id;
            $write = fn () => $this->anEntry(accountId: $account, categoryId: $category, concept: 'Cena con Ana García');

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->removeAll();
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($write, $this->waitsFor('treasury_locks'));
            DB::connection($first)->commit();

            $write();
            $this->assertSame(['Cena con Ana García'], DB::table('treasury_entries')->where('concept', 'like', '%Ana%')->pluck('concept')->all());
        });
    }

    public function test_the_vouchers_somebody_is_writing_are_waited_for(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $this->firstYear();
            $entry = $this->anEntry(categoryId: $this->aCategory()->id, vouchers: [new Voucher(null, 'https://example.org/1', 'F-1 Ana García')])->id;
            $chosen = $this->keys();
            $vouchers = app(VoucherServiceInterface::class);

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $vouchers->save($entry, new VoucherList([new Voucher(null, 'https://example.org/1', 'F-2 Ana García')]), $vouchers->of($entry)->fingerprint(), null);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(fn () => $this->remove($chosen), $this->waitsFor('treasury_entries'));
            DB::connection($first)->commit();

            // What was read is not there any more, so nothing goes until it is looked at again
            $this->assertThrows(fn () => $this->remove($chosen), static fn (Throwable $e): bool => $e instanceof NameRemovalRefusedException && $e->reason === NameRemovalRefusal::ChangedMeanwhile);
            $this->removeAll();
            $this->assertSame([], $this->keys());
        });
    }

    /**
     * @return Closure(Throwable): bool
     */
    private function waitsFor(string $table): Closure
    {
        return static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), $table);
    }

    private function removeAll(): void
    {
        $this->remove($this->keys());
    }

    /**
     * @param  list<string>  $chosen
     */
    private function remove(array $chosen): void
    {
        app(NameRemovalInterface::class)->remove($this->searched(), $chosen, null);
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        return array_map(static fn (NameMatchDTO $match): string => $match->key(), app(NameSearchInterface::class)->find([$this->searched()]));
    }

    private function searched(): SearchedName
    {
        return SearchedName::fromString('Ana García');
    }
}
