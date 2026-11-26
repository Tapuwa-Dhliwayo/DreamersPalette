<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the author last was (book, chapter, world, world tool), so Home can offer one-click continue on any device.
        Schema::table('publishing_profiles', function (Blueprint $table): void {
            $table->json('last_opened')->nullable()->after('bio');
        });
    }

    public function down(): void
    {
        Schema::table('publishing_profiles', function (Blueprint $table): void {
            $table->dropColumn('last_opened');
        });
    }
};
