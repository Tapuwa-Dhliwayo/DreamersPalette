<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_world_atlas_readings', function (Blueprint $table): void {
            $table->timestamp('retry_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_world_atlas_readings', function (Blueprint $table): void {
            $table->dropColumn('retry_at');
        });
    }
};
