<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Categories of income and expense, each on a line of the official income statement (`model_line`,
 * null for those of equity). `reserved` names the ones the treasury itself files money in, one of
 * each at most.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_categories', function (Blueprint $table): void {
            $table->string('model_line', 40)->nullable();
            $table->boolean('is_prize')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('reserved', 30)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('treasury_categories', function (Blueprint $table): void {
            $table->dropUnique(['reserved']);
            $table->dropColumn(['model_line', 'is_prize', 'is_active', 'reserved']);
        });
    }
};
