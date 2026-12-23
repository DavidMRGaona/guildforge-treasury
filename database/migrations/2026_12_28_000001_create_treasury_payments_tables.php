<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The payments other modules receive (core, docs/modules/payment-sources.md) and the ledger follows.
 *
 * - `treasury_payment_sources`: the sources somebody asked to follow, and how the last pass went.
 * - `treasury_payments`: one row per payment, whatever entries it has: its unique key and its lock are
 *   what keep it from being entered twice. It says what the ledger follows; what is null has not been
 *   read yet. Never who paid.
 * - `treasury_payment_notices`: what was announced and is still to be dealt with, a row per notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_payment_sources', function (Blueprint $table): void {
            $table->string('type', 100)->primary();
            $table->string('label', 200);
            $table->foreignUuid('activated_by')->nullable()->constrained('users')->nullOnDelete();
            // The one under way, and when the last one that got to its end did
            $table->boolean('is_passing')->default(false);
            $table->timestamp('pass_started_at')->nullable();
            $table->timestamp('pass_ended_at')->nullable();
            $table->string('pass_outcome', 20)->nullable();
            $table->json('rejected_ids')->nullable();
            $table->unsignedInteger('rejected_count')->default(0);
            $table->timestamps();
        });

        Schema::create('treasury_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source_type', 100);
            $table->string('source_id', 191);
            $table->string('state', 20);
            $table->string('waits_for', 20)->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('method', 20)->nullable();
            $table->string('concept', 200)->nullable();
            // The account it was given by its method, to tell whether somebody chose another
            $table->foreignUuid('account_id')->nullable()->constrained('treasury_accounts')->nullOnDelete();
            $table->timestamp('unavailable_since')->nullable();
            $table->timestamp('kept_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id']);
            $table->index('state');
            $table->index('unavailable_since');
        });

        Schema::create('treasury_payment_notices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source_type', 100);
            $table->string('source_id', 191);
            $table->string('notice', 20);
            $table->timestamp('created_at')->nullable();

            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_payment_notices');
        Schema::dropIfExists('treasury_payments');
        Schema::dropIfExists('treasury_payment_sources');
    }
};
