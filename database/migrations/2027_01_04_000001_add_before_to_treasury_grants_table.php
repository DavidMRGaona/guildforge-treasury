<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What had come in of a grant and been spent of it before the first fiscal year, which no entry of
 * the ledger says. What the opening had to be collected of it needs nothing new: it says its grant
 * in `treasury_pendings.grant_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_grants', function (Blueprint $table): void {
            $table->unsignedBigInteger('received_before_cents')->nullable();
            $table->unsignedBigInteger('spent_before_cents')->nullable();
        });
    }

    public function down(): void
    {
        // The version before knows no pending of the opening that is of a grant
        DB::table('treasury_pendings')->where('origin', 'opening')->update(['grant_id' => null]);

        Schema::table('treasury_grants', function (Blueprint $table): void {
            $table->dropColumn(['received_before_cents', 'spent_before_cents']);
        });
    }
};
