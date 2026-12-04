<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing rows and their version snapshots are image maps. An atlas map keeps its generator
        // definition and V2 state here, and the PNG the editor saves goes in image_path like any image.
        Schema::table('studio_world_maps', function (Blueprint $table): void {
            $table->string('kind', 20)->default('image')->after('world_id');
            $table->json('atlas_definition')->nullable()->after('notes_md');
            $table->json('atlas_state')->nullable()->after('atlas_definition');
            $table->string('atlas_engine', 40)->nullable()->after('atlas_state');
            // For a map built from the world's records: the geography fingerprint it was compiled from.
            $table->char('atlas_source', 64)->nullable()->after('atlas_engine');
            $table->index(['world_id', 'kind']);
        });
    }

    public function down(): void {}
};
