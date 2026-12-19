<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A proposal is new geography read from the records and placed around an established atlas
     * without touching it. It binds what it was made from (the parent revision and foundation,
     * the immutable reading set) to what it would become (the candidate foundation), so the
     * author accepts exactly what they reviewed or nothing.
     */
    public function up(): void
    {
        Schema::create('studio_atlas_proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->unsignedBigInteger('world_map_id');
            $table->unsignedInteger('parent_revision');
            $table->char('base_manifest', 64)->nullable();
            $table->unsignedBigInteger('reading_set_id');
            $table->string('status', 20);
            $table->json('selected')->nullable()->comment('The keys the author asked to place; null means every new place found.');
            $table->json('additions')->nullable()->comment('The keys the candidate adds.');
            $table->char('source', 64)->nullable();
            $table->char('candidate_manifest', 64)->nullable();
            $table->json('review')->nullable();
            $table->json('checks')->nullable();
            $table->text('problem')->nullable();
            $table->json('problem_features')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['world_map_id', 'id']);
            $table->index('candidate_manifest');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_atlas_proposals');
    }
};
