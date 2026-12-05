<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_world_atlas_readings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id')->unique();
            $table->string('status', 20);
            $table->uuid('worker_token')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('read')->default(0);
            $table->json('attempted_keys')->nullable();
            $table->json('failed_keys')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_world_atlas_readings');
    }
};
