<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a payment of another module first changed the figures of a year already closed: what was
 * closed is not what the ledger says any more, so it is not approved until it is closed again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_fiscal_years', function (Blueprint $table): void {
            $table->timestamp('outdated_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('treasury_fiscal_years', function (Blueprint $table): void {
            $table->dropColumn('outdated_since');
        });
    }
};
