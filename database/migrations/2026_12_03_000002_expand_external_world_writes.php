<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_worlds', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
        });
        Schema::table('studio_world_write_batches', function (Blueprint $table): void {
            $table->index(['user_id', 'client_id', 'request_id'], 'world_write_client_request_lookup');
        });
        Schema::table('studio_naming_conventions', function (Blueprint $table): void {
            $table->softDeletes();
            $table->unsignedBigInteger('archived_by')->nullable();
        });
        Schema::create('account_external_world_capabilities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->uuid('client_id');
            $table->string('capability', 32);
            $table->unique(['user_id', 'client_id', 'capability'], 'external_world_capability_unique');
        });
    }

    public function down(): void
    {
        Schema::table('studio_naming_conventions', function (Blueprint $table): void {
            $table->dropSoftDeletes();
            $table->dropColumn('archived_by');
        });
        Schema::table('studio_world_write_batches', fn (Blueprint $table) => $table->dropIndex('world_write_client_request_lookup'));
        Schema::dropIfExists('account_external_world_capabilities');
        Schema::table('studio_worlds', fn (Blueprint $table) => $table->dropColumn('revision'));
    }
};
