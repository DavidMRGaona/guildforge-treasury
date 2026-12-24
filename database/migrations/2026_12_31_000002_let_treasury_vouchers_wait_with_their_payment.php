<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An automatic entry may leave the ledger while its payment waits (for its fiscal year, say) and come
 * back as another: meanwhile its vouchers are of the payment. Each row is of one or of the other, and
 * one that waits says which entry it left, whose history tells what becomes of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->uuid('entry_id')->nullable()->change();
            $table->foreignUuid('payment_id')->nullable()->constrained('treasury_payments')->restrictOnDelete();
            $table->uuid('left_entry_id')->nullable();
            $table->index(['payment_id', 'sort']);
        });
    }

    /**
     * The entry may still be missing afterwards: one that waits would refuse anything else, and
     * uninstalling the module with its data goes through here
     */
    public function down(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropForeign(['payment_id']);
            $table->dropIndex(['payment_id', 'sort']);
        });
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropColumn(['payment_id', 'left_entry_id']);
        });
    }
};
