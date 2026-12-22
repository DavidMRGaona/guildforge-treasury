<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\CategoryRefusal;

final class CategoryRefusedException extends DomainException
{
    private function __construct(public readonly CategoryRefusal $reason)
    {
        parent::__construct(sprintf('The change to the category is refused (%s)', $reason->value));
    }

    public static function because(CategoryRefusal $reason): self
    {
        return new self($reason);
    }
}
