<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activity some income or expense is of, if any. A reversal is of the one of what it undoes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->foreignUuid('activity_id')->nullable()->constrained('treasury_activities')->restrictOnDelete();
            $table->index('activity_id');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->dropForeign(['activity_id']);
            $table->dropIndex(['activity_id']);
            $table->dropColumn('activity_id');
        });
    }
};
