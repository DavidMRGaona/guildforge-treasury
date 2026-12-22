<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;

final readonly class EloquentAccountRepository implements AccountRepositoryInterface
{
    public function find(string $id): ?Account
    {
        $model = TreasuryAccountModel::query()->find($id);

        return $model instanceof TreasuryAccountModel ? $this->toEntity($model) : null;
    }

    public function all(): array
    {
        return array_values(TreasuryAccountModel::query()->orderBy('sort')->orderBy('name')->get()->map($this->toEntity(...))->all());
    }

    public function names(): array
    {
        $names = [];

        foreach (TreasuryAccountModel::query()->get(['id', 'name']) as $account) {
            $names[$account->id] = $account->name;
        }

        return $names;
    }

    public function save(Account $account): void
    {
        // The id is the entity's, not one HasUuids would make up: it is not fillable, so it is set apart
        $model = TreasuryAccountModel::query()->find($account->id) ?? (new TreasuryAccountModel)->forceFill(['id' => $account->id]);
        $model->fill([
            'name' => $account->name->value,
            'type' => $account->type->value,
            'iban' => $account->iban?->value,
            'sort' => $account->sort,
            'is_active' => $account->isActive,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryAccountModel::query()->whereKey($id)->delete();
    }

    /**
     * Compared in PHP: lower() in SQLite only folds ASCII, and the list is short
     */
    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool
    {
        return TreasuryAccountModel::query()
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            ->pluck('name')
            ->contains(static fn (string $other): bool => mb_strtolower($other) === $name->comparisonKey());
    }

    public function nextSort(): int
    {
        $last = TreasuryAccountModel::query()->max('sort');

        return (is_numeric($last) ? (int) $last : 0) + 1;
    }

    private function toEntity(TreasuryAccountModel $model): Account
    {
        $type = AccountType::from($model->type);

        return new Account(
            id: $model->id,
            name: CatalogueName::fromString($model->name),
            type: $type,
            iban: $type === AccountType::Bank && $model->iban !== null ? Iban::fromString($model->iban) : null,
            sort: $model->sort,
            isActive: $model->is_active,
        );
    }
}
