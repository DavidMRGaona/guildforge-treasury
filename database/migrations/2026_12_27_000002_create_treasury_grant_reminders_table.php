<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which reminders of the deadline of a grant have been sent, so each goes out once however often the
 * task runs. By deadline: one put off is reminded of again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_grant_reminders', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('grant_id')->constrained('treasury_grants')->cascadeOnDelete();
            $table->date('justify_by');
            $table->unsignedSmallInteger('days_before');
            $table->timestamp('created_at')->nullable();

            $table->unique(['grant_id', 'justify_by', 'days_before']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_grant_reminders');
    }
};
