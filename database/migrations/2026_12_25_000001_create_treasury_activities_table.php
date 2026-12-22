<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the association organizes (a conference, a tournament), to tell what each one costs. The
 * record of the site it is about is kept as its type and id only: whoever may see it reads its
 * title when it is shown. One that has been used is archived, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_activities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 80)->unique();
            $table->string('description', 1000)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('link_type', 100)->nullable();
            $table->string('link_id', 100)->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamps();

            $table->index('is_archived');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_activities');
    }
};
