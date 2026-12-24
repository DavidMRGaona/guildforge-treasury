<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The annual accounts of each fiscal year. The report («memoria») is written while the year is not
 * approved and outlives a reopening. `figures` is the copy made when the year is closed
 * (Domain\ValueObjects\Accounts\AnnualAccounts, with its own format number), null while it is open;
 * once the general assembly approves it, it says when and in which minutes. The figures are JSON and
 * no JSONB: they are read back exactly as they were written, and never searched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_annual_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('fiscal_year_id')->unique()->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->text('report')->nullable();
            $table->unsignedBigInteger('inventory_cents')->nullable();
            $table->string('inventory_reference', 200)->nullable();
            $table->json('figures')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->date('assembly_on')->nullable();
            $table->string('minutes', 200)->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_annual_accounts');
    }
};
