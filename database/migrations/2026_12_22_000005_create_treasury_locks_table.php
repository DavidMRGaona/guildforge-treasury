<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rows only to be locked (TreasuryWriteLock): what opens, closes or deletes a fiscal year, changes
 * its opening, the accounts or the settings takes the row for itself, so the rules that look at
 * several of them hold whatever the treasury keeps. The row is created by whoever needs it first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_locks', function (Blueprint $table): void {
            $table->string('name', 50)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_locks');
    }
};
