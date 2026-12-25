<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a name was last taken out of the accounts a year was closed with. Their figures never change:
 * the accounts say it, so nobody wonders why they do not read as they were printed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_annual_accounts', function (Blueprint $table): void {
            $table->timestamp('names_removed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('treasury_annual_accounts', function (Blueprint $table): void {
            $table->dropColumn('names_removed_at');
        });
    }
};
