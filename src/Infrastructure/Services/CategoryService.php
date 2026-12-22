<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\CategoryNotFoundException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class CategoryService implements CategoryServiceInterface
{
    public function __construct(
        private CategoryRepositoryInterface $categories,
        private OpeningRepositoryInterface $openings,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(CategoryDataDTO $data): Category
    {
        return DB::transaction(function () use ($data): Category {
            $this->lock->acquire();

            return $this->save($this->category(Str::uuid7()->toString(), $data, null), null);
        });
    }

    public function update(string $id, CategoryDataDTO $data, string $read): Category
    {
        return DB::transaction(function () use ($id, $data, $read): Category {
            $this->lock->acquire();
            $before = $this->find($id);
            $this->refuse(hash_equals($before->fingerprint(), $read) ? null : CategoryRefusal::ChangedMeanwhile);

            // Before it is made: a reserved one made otherwise is no category at all
            if ($before->reserved instanceof ReservedCategory && ($data->type !== $before->type || $data->line !== $before->line || ! $data->isActive)) {
                $this->refuse(CategoryRefusal::Reserved);
            }

            $after = $this->category($id, $data, $before->reserved);

            if ($after->type !== $before->type || $after->equityKind !== $before->equityKind) {
                $this->refuse($this->typeRefusal($id));
            }

            return $this->save($after, $id);
        });
    }

    public function delete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $this->lock->acquire();
            $this->refuse($this->deletionRefusal($id));
            $this->categories->delete($id);
        });
    }

    public function deletionRefusal(string $id): ?CategoryRefusal
    {
        return $this->typeRefusal($id);
    }

    public function typeRefusal(string $id): ?CategoryRefusal
    {
        return match (true) {
            $this->find($id)->reserved instanceof ReservedCategory => CategoryRefusal::Reserved,
            $this->openings->hasCategory($id) => CategoryRefusal::InOpening,
            default => null,
        };
    }

    private function category(string $id, CategoryDataDTO $data, ?ReservedCategory $reserved): Category
    {
        $isEquity = $data->type === CategoryType::Equity;

        return new Category(
            id: $id,
            name: CatalogueName::fromString($data->name),
            type: $data->type,
            line: $isEquity ? null : $data->line,
            equityKind: $isEquity ? $data->equityKind : null,
            isPrize: $data->isPrize && $data->type === CategoryType::Expense,
            isActive: $data->isActive,
            reserved: $reserved,
        );
    }

    private function save(Category $category, ?string $edited): Category
    {
        $this->refuse($this->categories->nameTaken($category->name, $edited) ? CategoryRefusal::NameTaken : null);
        $this->categories->save($category);

        return $category;
    }

    private function find(string $id): Category
    {
        return $this->categories->find($id) ?? throw CategoryNotFoundException::withId($id);
    }

    private function refuse(?CategoryRefusal $refusal): void
    {
        if ($refusal instanceof CategoryRefusal) {
            throw CategoryRefusedException::because($refusal);
        }
    }
}
