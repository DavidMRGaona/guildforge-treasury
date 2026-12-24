<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is left pending when a year ends says what it counts as in that year, and may say what it was
 * for and which grant pays for it. One of the opening says none of it: it counts in no result.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_pendings', function (Blueprint $table): void {
            $table->foreignUuid('category_id')->nullable()->constrained('treasury_categories')->restrictOnDelete();
            $table->foreignUuid('activity_id')->nullable()->constrained('treasury_activities')->restrictOnDelete();
            $table->foreignUuid('grant_id')->nullable()->constrained('treasury_grants')->restrictOnDelete();

            $table->index('category_id');
            $table->index('activity_id');
            $table->index('grant_id');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_pendings', function (Blueprint $table): void {
            foreach (['category_id', 'activity_id', 'grant_id'] as $column) {
                $table->dropForeign([$column]);
                $table->dropIndex([$column]);
                $table->dropColumn($column);
            }
        });
    }
};
