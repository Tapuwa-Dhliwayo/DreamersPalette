<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the atlas extraction read from one world record. A record is read again only when its
        // fingerprint (its text plus the extraction contract and model) changes, so maps never depend
        // on a fresh model call and unchanged canon is never sent twice.
        Schema::create('studio_world_geography_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->string('record_key', 40);
            $table->char('fingerprint', 64);
            $table->string('status', 20);
            $table->json('extraction')->nullable();
            $table->string('contract', 20);
            $table->string('model', 120);
            $table->unsignedTinyInteger('passes');
            $table->decimal('cost', 10, 6)->default(0);
            $table->text('error')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['world_id', 'record_key']);
            $table->index(['world_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_world_geography_records');
    }
};
