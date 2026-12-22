<?php

declare(strict_types=1);

namespace Modules\Treasury\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Treasury\Infrastructure\Services\UsualCategories;

/**
 * Runs when the module is first enabled, on every site: the treasury needs its reserved
 * categories. The core runs it once and it does nothing a second time.
 */
final class UsualCategoriesSeeder extends Seeder
{
    /**
     * The core's seeder runner calls run() without arguments: the service is resolved here
     */
    public function run(): void
    {
        app(UsualCategories::class)->create();
    }
}
