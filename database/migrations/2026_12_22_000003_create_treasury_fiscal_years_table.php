<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The fiscal years, one after another. `position` numbers them from 1 and, with the unique start,
 * keeps two people from opening the same one. `unapproved` is true while a closed year waits for
 * the general assembly and null otherwise, so its unique index keeps one such year at most, in both
 * databases. The model fills it in whenever it is saved (TreasuryFiscalYearModel): a status written
 * around the model has to write the mark too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_fiscal_years', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedInteger('position')->unique();
            $table->string('label', 9)->unique();
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->string('status', 20);
            $table->boolean('unapproved')->nullable()->unique();
            $table->foreignUuid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_fiscal_years');
    }
};
