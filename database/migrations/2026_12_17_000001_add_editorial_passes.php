<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['studio_manuscripts', 'studio_chapters'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->json('editorial_settings')->nullable());
        }
        Schema::create('studio_editorial_passes', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch');
            $table->uuid('run_uuid')->unique();
            $table->unsignedBigInteger('author_id');
            $table->unsignedBigInteger('manuscript_id');
            $table->unsignedBigInteger('chapter_id');
            $table->string('title');
            $table->unsignedInteger('draft_number');
            $table->unsignedInteger('revision');
            $table->unsignedInteger('applied_revision')->nullable();
            $table->unsignedBigInteger('connection_id')->nullable();
            $table->unsignedInteger('connection_revision')->nullable();
            $table->string('provider');
            $table->string('model')->nullable();
            $table->json('settings');
            $table->json('selection')->nullable();
            $table->longText('source');
            $table->json('findings');
            $table->json('accepted')->nullable();
            $table->unsignedInteger('completed')->default(0);
            $table->unsignedInteger('total');
            $table->unsignedInteger('rejected')->default(0);
            $table->unsignedInteger('affected')->default(0);
            $table->unsignedInteger('paragraphs')->default(0);
            $table->unsignedInteger('corrections')->default(0);
            $table->unsignedInteger('reviews')->default(0);
            $table->unsignedInteger('concerns')->default(0);
            $table->string('status', 20);
            $table->string('notice')->nullable();
            $table->timestamps();
            $table->unique(['batch', 'chapter_id']);
            $table->index(['manuscript_id', 'author_id', 'id']);
        });
        Schema::table('studio_assistant_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('turn_id')->nullable()->change();
            $table->unsignedBigInteger('editorial_pass_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (DB::table('studio_assistant_requests')->whereNull('turn_id')->exists()) {
            throw new RuntimeException('Preserve editorial request history before rolling back.');
        }
        Schema::table('studio_assistant_requests', function (Blueprint $table) {
            $table->dropIndex(['editorial_pass_id']);
            $table->dropColumn('editorial_pass_id');
            $table->unsignedBigInteger('turn_id')->nullable(false)->change();
        });
        Schema::dropIfExists('studio_editorial_passes');
        foreach (['studio_manuscripts', 'studio_chapters'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('editorial_settings'));
        }
    }
};
