<?php

use App\Models\WorldGeographyReading;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every reading the atlas extraction produces is kept, so a map revision can name exactly
 * what it was compiled from. studio_world_geography_records stays the current reading of
 * each record and points at its history row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_world_geography_readings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('world_id');
            $table->string('record_key', 40);
            $table->char('fingerprint', 64);
            $table->string('status', 20);
            $table->json('extraction')->nullable();
            $table->char('extraction_hash', 64)->nullable();
            $table->string('contract', 20);
            $table->string('model', 120);
            $table->unsignedTinyInteger('passes');
            $table->decimal('cost', 10, 6)->default(0);
            $table->text('error')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['world_id', 'record_key', 'id']);
        });

        Schema::table('studio_world_geography_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('reading_id')->nullable()->after('world_id');
            $table->index('reading_id');
        });

        // Today's readings become the first history row of each record; their stored cost is
        // what every earlier read of the record cost in total.
        DB::table('studio_world_geography_records')->orderBy('id')->each(function (object $record): void {
            $id = DB::table('studio_world_geography_readings')->insertGetId([
                'world_id' => $record->world_id, 'record_key' => $record->record_key, 'fingerprint' => $record->fingerprint,
                'status' => $record->status, 'extraction' => $record->extraction,
                'extraction_hash' => $record->extraction === null ? null : WorldGeographyReading::hashExtraction(json_decode($record->extraction, true)),
                'contract' => $record->contract, 'model' => $record->model, 'passes' => $record->passes, 'cost' => $record->cost,
                'error' => $record->error, 'read_at' => $record->read_at, 'created_at' => $record->updated_at ?? now(),
            ]);
            DB::table('studio_world_geography_records')->where('id', $record->id)->update(['reading_id' => $id]);
        });
    }

    public function down(): void
    {
        Schema::table('studio_world_geography_records', function (Blueprint $table): void {
            $table->dropIndex(['reading_id']);
            $table->dropColumn('reading_id');
        });
        Schema::dropIfExists('studio_world_geography_readings');
    }
};
