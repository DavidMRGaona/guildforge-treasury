<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the entry of a payment settled when it left the ledger, for when it is entered again: whether
 * it was given as settled whole goes with it. Null while an entry says it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_payments', function (Blueprint $table): void {
            $table->foreignUuid('settled_pending_id')->nullable()->constrained('treasury_pendings')->nullOnDelete();
            $table->boolean('settled_whole')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('treasury_payments', function (Blueprint $table): void {
            $table->dropForeign(['settled_pending_id']);
            $table->dropColumn(['settled_pending_id', 'settled_whole']);
        });
    }
};
