<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a treasury account really held at the end of a day, beside what the ledger said when it was
 * checked. Never edited. Whether it squares is worked out against the ledger as it is now. Neither
 * the account nor the fiscal year of a check is deleted while it is there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_balance_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->date('checked_on');
            $table->bigInteger('real_cents');
            $table->bigInteger('book_cents');
            $table->string('note', 500)->nullable();
            $table->foreignUuid('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['account_id', 'checked_on']);
            $table->index('fiscal_year_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_balance_checks');
    }
};
