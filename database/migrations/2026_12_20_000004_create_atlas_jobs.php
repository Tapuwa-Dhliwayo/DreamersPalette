<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Engine work for a map, run by a detached worker under a lease and recovered by the scheduler. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_atlas_jobs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->unsignedBigInteger('world_map_id');
            $table->unsignedBigInteger('proposal_id')->nullable();
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->json('input');
            $table->json('result')->nullable();
            $table->string('stage', 40)->nullable();
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('error')->nullable();
            $table->uuid('worker_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedBigInteger('created_by');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'lease_until']);
            $table->index(['world_map_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_atlas_jobs');
    }
};
