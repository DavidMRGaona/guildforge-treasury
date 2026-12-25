<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed what of the treasury, and when: written in the same transaction as the change and
 * kept as long as the site keeps its internal records. `subject_id` has no foreign key on purpose, so what was deleted leaves its
 * trace. `changes` is a list of fields with what they said before and after, names as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('subject_type', 20);
            $table->uuid('subject_id');
            $table->string('action', 20);
            $table->json('changes');
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['subject_type', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_changes');
    }
};
