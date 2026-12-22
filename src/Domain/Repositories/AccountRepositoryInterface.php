<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;

interface AccountRepositoryInterface
{
    public function find(string $id): ?Account;

    /**
     * In their order
     *
     * @return list<Account>
     */
    public function all(): array;

    /**
     * What each one is called, by id
     *
     * @return array<string, string>
     */
    public function names(): array;

    public function save(Account $account): void;

    public function delete(string $id): void;

    /**
     * Whether another account has the name, ignoring capitals
     */
    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool;

    public function nextSort(): int;
}
