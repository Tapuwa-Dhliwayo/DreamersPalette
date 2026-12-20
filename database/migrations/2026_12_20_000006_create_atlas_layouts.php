<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A layout is the whole world drawn again from the records with a new seed, kept beside the
     * established atlas so the author can compare and choose without losing the map they have.
     * Its frozen foundation carries the definition and state; nothing changes until it is chosen.
     */
    public function up(): void
    {
        Schema::create('studio_atlas_layouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->unsignedBigInteger('world_map_id');
            $table->string('seed', 80);
            $table->unsignedBigInteger('reading_set_id');
            $table->string('status', 20);
            $table->char('source', 64)->nullable();
            $table->char('manifest', 64)->nullable();
            $table->json('realms')->nullable()->comment('Realm ids in the order the layout defines them.');
            $table->text('problem')->nullable();
            $table->unsignedInteger('chosen_revision')->nullable()->comment('The atlas revision this layout became.');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->index(['world_map_id', 'id']);
            $table->index('manifest');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_atlas_layouts');
    }
};
