<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ledger. `amount_cents` is always above zero; `effect_cents` is what it does to `account_id`
 * (below zero when money goes out), worked out by the entry and written with it, so balances and
 * totals are plain sums. A transfer does the opposite to `to_account_id`. Nothing an entry names is
 * deleted while it is there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->string('kind', 20);
            $table->date('occurred_on');
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->foreignUuid('to_account_id')->nullable()->constrained('treasury_accounts')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->bigInteger('effect_cents');
            $table->foreignUuid('category_id')->nullable()->constrained('treasury_categories')->restrictOnDelete();
            $table->string('movement', 30)->nullable();
            $table->string('concept', 200);
            $table->string('counterparty', 150)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->uuid('reverses_entry_id')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['fiscal_year_id', 'occurred_on']);
            $table->index(['account_id', 'occurred_on']);
            $table->index('to_account_id');
            $table->index('category_id');
            $table->index('reverses_entry_id');
        });

        // Once the table has its primary key, which PostgreSQL asks of what is named
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->foreign('reverses_entry_id')->references('id')->on('treasury_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_entries');
    }
};
