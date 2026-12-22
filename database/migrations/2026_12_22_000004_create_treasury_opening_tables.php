<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the association had and owed when its first fiscal year started, in whole cents. An account
 * with no row held nothing, so an account with a row is one that cannot be deleted. Things pending
 * keep where they come from: a closing leaves its own in the same table. No year is deleted while
 * any of it is left: the service empties the opening first, so nothing goes unnoticed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_opening_balances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->timestamps();

            $table->unique(['fiscal_year_id', 'account_id']);
        });

        Schema::create('treasury_opening_equity', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->foreignUuid('category_id')->unique()->constrained('treasury_categories')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('treasury_pendings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->string('origin', 20);
            $table->string('direction', 20);
            $table->string('concept', 200);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['fiscal_year_id', 'origin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_pendings');
        Schema::dropIfExists('treasury_opening_equity');
        Schema::dropIfExists('treasury_opening_balances');
    }
};
