<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The grants the association asks for, and the part of each entry of the ledger that is of one.
 * `amount_cents` is always above zero; `counted_cents` is what it adds to the figures of the grant,
 * below zero in a reversal, so they are plain sums.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('granter', 150);
            $table->string('reference', 120);
            $table->string('purpose', 1000)->nullable();
            $table->foreignUuid('activity_id')->constrained('treasury_activities')->restrictOnDelete();
            $table->string('status', 20);
            $table->unsignedBigInteger('requested_cents')->nullable();
            $table->unsignedBigInteger('granted_cents')->nullable();
            $table->date('granted_on')->nullable();
            $table->date('runs_from')->nullable();
            $table->date('runs_until')->nullable();
            $table->date('justify_by')->nullable();
            $table->text('report')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index('activity_id');
            $table->index(['status', 'justify_by']);
        });

        Schema::create('treasury_grant_shares', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('entry_id')->constrained('treasury_entries')->restrictOnDelete();
            $table->foreignUuid('grant_id')->constrained('treasury_grants')->restrictOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('amount_cents');
            $table->bigInteger('counted_cents');
            $table->timestamps();

            $table->unique(['entry_id', 'grant_id']);
            $table->index(['grant_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_grant_shares');
        Schema::dropIfExists('treasury_grants');
    }
};
