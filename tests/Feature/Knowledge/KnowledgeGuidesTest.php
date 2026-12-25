<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Knowledge;

use Tests\Support\Modules\ModuleTestCase;

final class KnowledgeGuidesTest extends ModuleTestCase
{
    public function test_guides_are_valid(): void
    {
        $this->assertModuleKnowledgeGuidesAreValid('treasury');
    }
}
