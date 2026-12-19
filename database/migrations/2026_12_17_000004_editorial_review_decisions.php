<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_editorial_passes', function (Blueprint $table) {
            $table->json('decisions')->nullable();
            $table->json('applications')->nullable();
            $table->unsignedInteger('review_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('studio_editorial_passes', fn (Blueprint $table) => $table->dropColumn(['decisions', 'applications', 'review_version']));
    }
};
