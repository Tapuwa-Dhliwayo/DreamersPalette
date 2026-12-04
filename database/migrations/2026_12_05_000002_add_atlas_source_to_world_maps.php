<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Some local Atlas databases already have this column from the initial rollout.
        if (Schema::hasColumn('studio_world_maps', 'atlas_source')) {
            return;
        }

        Schema::table('studio_world_maps', function (Blueprint $table): void {
            $table->char('atlas_source', 64)->nullable()->after('atlas_engine');
        });
    }

    public function down(): void {}
};
