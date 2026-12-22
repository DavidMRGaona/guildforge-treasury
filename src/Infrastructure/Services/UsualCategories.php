<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * The categories most associations need, to start with. Created once: the reserved ones can never
 * be deleted, so while they are there it does nothing, and whatever was renamed or deleted since
 * stays as it is.
 */
final readonly class UsualCategories
{
    /** @var array<string, ModelLine> */
    private const array INCOME = [
        'Inscripciones y aportaciones de participantes' => ModelLine::UserContributions,
        'Patrocinios y colaboraciones' => ModelLine::Sponsorship,
        'Donaciones' => ModelLine::GrantsAndDonations,
        'Ventas' => ModelLine::Trading,
        'Otros ingresos' => ModelLine::OtherIncome,
        'Intereses a favor' => ModelLine::FinancialIncome,
    ];

    /** @var array<string, ModelLine> */
    private const array EXPENSES = [
        'Gastos de voluntariado' => ModelLine::CollaborationAndBoard,
        'Gastos de la junta' => ModelLine::CollaborationAndBoard,
        'Reintegro de subvenciones' => ModelLine::RepaidGrants,
        'Material y juegos' => ModelLine::Supplies,
        'Alquiler del local' => ModelLine::OtherCosts,
        'Suministros' => ModelLine::OtherCosts,
        'Seguros' => ModelLine::OtherCosts,
        'Comisiones bancarias' => ModelLine::OtherCosts,
        'Publicidad e imprenta' => ModelLine::OtherCosts,
        'Gestoría y servicios profesionales' => ModelLine::OtherCosts,
        'Web y programas informáticos' => ModelLine::OtherCosts,
        'Tasas y tributos' => ModelLine::OtherCosts,
        'Otros gastos' => ModelLine::OtherCosts,
    ];

    /** @var array<string, ModelLine> */
    private const array PRIZES = [
        'Premios en metálico' => ModelLine::MonetaryAid,
        'Premios en especie' => ModelLine::NonMonetaryAid,
    ];

    public function __construct(
        private CategoryRepositoryInterface $categories,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(): void
    {
        DB::transaction(function (): void {
            $this->lock->acquire();

            foreach (ReservedCategory::cases() as $reserved) {
                if ($this->categories->reserved($reserved) instanceof Category) {
                    return;
                }
            }

            foreach (ReservedCategory::cases() as $reserved) {
                $this->categories->save(new Category(Str::uuid7()->toString(), $this->freeName($this->reservedName($reserved)), CategoryType::Income, $reserved->line(), reserved: $reserved));
            }

            $this->add(self::INCOME, CategoryType::Income);
            $this->add(self::PRIZES, CategoryType::Expense, isPrize: true);
            $this->add(self::EXPENSES, CategoryType::Expense);
        });
    }

    /**
     * One whose name is taken is left out: the association has its own
     *
     * @param  array<string, ModelLine>  $lines
     */
    private function add(array $lines, CategoryType $type, bool $isPrize = false): void
    {
        foreach ($lines as $name => $line) {
            $name = CatalogueName::fromString($name);

            if (! $this->categories->nameTaken($name)) {
                $this->categories->save(new Category(Str::uuid7()->toString(), $name, $type, $line, isPrize: $isPrize));
            }
        }
    }

    private function reservedName(ReservedCategory $reserved): string
    {
        return match ($reserved) {
            ReservedCategory::MembershipFees => 'Cuotas de asociados',
            ReservedCategory::Grants => 'Subvenciones de la actividad',
        };
    }

    /**
     * A reserved one is always created: with a number after its name when it is taken
     */
    private function freeName(string $name): CatalogueName
    {
        $free = CatalogueName::fromString($name);

        for ($number = 2; $this->categories->nameTaken($free); $number++) {
            $free = CatalogueName::fromString($name.' ('.$number.')');
        }

        return $free;
    }
}
