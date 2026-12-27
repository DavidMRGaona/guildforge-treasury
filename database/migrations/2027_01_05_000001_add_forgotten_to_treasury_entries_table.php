<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When who paid or was paid, the notes and the vouchers of an entry went, at the end of the site's
 * period for them, and how many vouchers it had: nobody takes it later for one that had none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->timestamp('forgotten_at')->nullable();
            $table->unsignedSmallInteger('forgotten_vouchers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->dropColumn(['forgotten_at', 'forgotten_vouchers']);
        });
    }
};
