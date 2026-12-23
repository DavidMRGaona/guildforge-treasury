<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payment of another module an entry comes from, if any. A payment has one entry in force at
 * most: when what changed is in an approved year, that one stays, a reversal undoes it and another
 * says it again, all of the same payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->foreignUuid('payment_id')->nullable()->constrained('treasury_payments')->restrictOnDelete();
            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->dropForeign(['payment_id']);
            $table->dropIndex(['payment_id']);
            $table->dropColumn('payment_id');
        });
    }
};
