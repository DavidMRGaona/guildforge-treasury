<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the source of a payment says now, while it waits for a year that takes it: the ledger still
 * says `amount_cents`, in an approved one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('waiting_cents')->nullable();
        });
    }

    public function down(): void
    {
        // The version before knows these two under one reason
        DB::table('treasury_payments')->whereIn('waits_for', ['change', 'annulment'])->update(['waits_for' => 'open_year']);

        Schema::table('treasury_payments', function (Blueprint $table): void {
            $table->dropColumn('waiting_cents');
        });
    }
};
