<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which entries of the ledger say what a line of the bank says. A line may take several, and an entry
 * goes with one line of each account it moves: a transfer between two of the association is in the
 * statements of both. An entry that goes takes its match with it, whoever deletes it, and the line
 * waits again: nothing else has to be told.
 *
 * `is_entered` is for an entry written from the line, which goes with it when that is undone.
 * `treasury_statement_lines.is_loose`: somebody undid its match, so it is never matched by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_statement_matches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('line_id')->constrained('treasury_statement_lines')->cascadeOnDelete();
            $table->foreignUuid('entry_id')->constrained('treasury_entries')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->boolean('is_entered')->default(false);
            // Null when it was matched by itself
            $table->foreignUuid('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entry_id', 'account_id']);
            $table->index('line_id');
        });

        Schema::table('treasury_statement_lines', function (Blueprint $table): void {
            $table->boolean('is_loose')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('treasury_statement_lines', function (Blueprint $table): void {
            $table->dropColumn('is_loose');
        });

        Schema::dropIfExists('treasury_statement_matches');
    }
};
