<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was pending and is given up («dar de baja»): it moves no money, so it is no entry of the
 * ledger, and it counts in the result of the year it is given up in, in its category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_write_offs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('pending_id')->constrained('treasury_pendings')->restrictOnDelete();
            $table->foreignUuid('fiscal_year_id')->constrained('treasury_fiscal_years')->restrictOnDelete();
            $table->foreignUuid('category_id')->constrained('treasury_categories')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('reason', 1000);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('pending_id');
            $table->index('fiscal_year_id');
            $table->index('category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_write_offs');
    }
};
