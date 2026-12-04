<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_external_world_grants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->uuid('client_id');
            $table->unsignedBigInteger('world_id');
            $table->unique(['user_id', 'client_id', 'world_id'], 'external_world_grant_unique');
        });

        Schema::create('studio_world_write_batches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->unsignedBigInteger('user_id');
            $table->uuid('client_id');
            $table->string('client_name');
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->string('title');
            $table->json('summary');
            $table->json('changes');
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['world_id', 'client_id', 'request_id'], 'world_write_request_unique');
            $table->index(['world_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_world_write_batches');
        Schema::dropIfExists('account_external_world_grants');
    }
};
