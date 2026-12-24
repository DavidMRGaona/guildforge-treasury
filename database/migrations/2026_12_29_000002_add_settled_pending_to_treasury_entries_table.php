<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an entry settles of something pending. `settled_cents` has the sign of `effect_cents`, so what
 * counts in the result of its year is the difference between both, and what is left of the pending is
 * a plain sum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->foreignUuid('settles_pending_id')->nullable()->constrained('treasury_pendings')->restrictOnDelete();
            $table->bigInteger('settled_cents')->default(0);
            $table->index('settles_pending_id');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->dropForeign(['settles_pending_id']);
            $table->dropIndex(['settles_pending_id']);
            $table->dropColumn(['settles_pending_id', 'settled_cents']);
        });
    }
};
