<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the bank says of an account, line by line.
 *
 * - `treasury_statement_layouts`: which column of the sheets of its bank holds what, by the text of
 *   their headers, one row per account.
 * - `treasury_statement_imports`: each file imported, without its name nor its contents.
 * - `treasury_statement_lines`: its movements. `amount_cents` is below zero when money went out.
 *   `text` is what the bank wrote, which names people, and the only column that does; `text_key`, a
 *   keyed hash of it, tells one that comes again once the text is gone. None counts in the ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_statement_layouts', function (Blueprint $table): void {
            $table->foreignUuid('account_id')->primary()->constrained('treasury_accounts')->cascadeOnDelete();
            $table->json('columns');
            $table->timestamps();
        });

        Schema::create('treasury_statement_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->string('format', 10);
            $table->date('from_on');
            $table->date('to_on');
            // At the end of the day before the first, and of the last one; null when the bank does not say
            $table->bigInteger('opening_cents')->nullable();
            $table->bigInteger('closing_cents')->nullable();
            $table->foreignUuid('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['account_id', 'to_on']);
        });

        Schema::create('treasury_statement_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('import_id')->constrained('treasury_statement_imports')->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('treasury_accounts')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->date('occurred_on');
            $table->date('value_on')->nullable();
            $table->bigInteger('amount_cents');
            $table->bigInteger('balance_cents')->nullable();
            $table->string('text', 500)->nullable();
            $table->char('text_key', 64);
            // The one it may be again, for somebody to say
            $table->uuid('repeats_line_id')->nullable();
            $table->string('discard_reason', 20)->nullable();
            $table->string('discard_note', 200)->nullable();
            $table->foreignUuid('discarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('discarded_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'occurred_on']);
            $table->index(['import_id', 'position']);
            $table->index('repeats_line_id');
        });

        // Once the table has its primary key, which PostgreSQL asks of what is named
        Schema::table('treasury_statement_lines', function (Blueprint $table): void {
            $table->foreign('repeats_line_id')->references('id')->on('treasury_statement_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_statement_lines');
        Schema::dropIfExists('treasury_statement_imports');
        Schema::dropIfExists('treasury_statement_layouts');
    }
};
