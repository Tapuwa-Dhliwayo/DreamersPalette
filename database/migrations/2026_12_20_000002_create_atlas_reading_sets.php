<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The exact readings one atlas build was compiled from. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_atlas_reading_sets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->char('hash', 64);
            $table->char('fingerprint', 64);
            $table->json('readings');
            $table->timestamp('created_at');
            $table->unique(['world_id', 'hash']);
            $table->index(['world_id', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_atlas_reading_sets');
    }
};
