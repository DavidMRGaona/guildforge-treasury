<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is expected of each category, version after version: of a fiscal year, approved by the
 * general assembly, or of an activity for all it lasts, fixed by the board. One of the two owns it.
 * Only the last version may be a draft, so its number keeps two people from starting one each.
 * `category_name` is what the category was called when it was decided; blank in a draft, which
 * follows the catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_budgets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->nullable()->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->foreignUuid('activity_id')->nullable()->constrained('treasury_activities')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 20);
            $table->date('assembly_on')->nullable();
            $table->string('minutes', 200)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'version']);
            $table->unique(['activity_id', 'version']);
        });

        Schema::create('treasury_budget_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('budget_id')->constrained('treasury_budgets')->restrictOnDelete();
            $table->foreignUuid('category_id')->constrained('treasury_categories')->restrictOnDelete();
            $table->string('category_name', 80)->nullable();
            $table->unsignedBigInteger('amount_cents');

            $table->unique(['budget_id', 'category_id']);
            $table->index('category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_budget_lines');
        Schema::dropIfExists('treasury_budgets');
    }
};
