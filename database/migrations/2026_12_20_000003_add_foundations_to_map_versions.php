<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What made each map revision, the foundation and readings behind it, its previews and the
 * names an author gives to milestones. Versions stay immutable: previews and milestones are
 * separate rows, so neither ever updates a version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_map_versions', function (Blueprint $table): void {
            $table->string('kind', 20)->nullable()->after('revision');
            $table->char('manifest', 64)->nullable()->after('kind');
            $table->unsignedBigInteger('reading_set_id')->nullable()->after('manifest');
            $table->unsignedBigInteger('proposal_id')->nullable()->after('reading_set_id');
            $table->unsignedInteger('restored_revision')->nullable()->after('proposal_id');
            $table->index('manifest');
        });

        Schema::create('studio_map_version_previews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('map_version_id');
            $table->string('realm', 40);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->string('path');
            $table->char('manifest', 64);
            $table->boolean('approximate');
            $table->timestamp('created_at');
            $table->unique(['map_version_id', 'realm', 'width']);
        });

        Schema::create('studio_map_milestones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_map_id');
            $table->unsignedInteger('revision');
            $table->string('name', 120);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->unique(['world_map_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_map_milestones');
        Schema::dropIfExists('studio_map_version_previews');
        Schema::table('studio_map_versions', function (Blueprint $table): void {
            $table->dropIndex(['manifest']);
            $table->dropColumn(['kind', 'manifest', 'reading_set_id', 'proposal_id', 'restored_revision']);
        });
    }
};
