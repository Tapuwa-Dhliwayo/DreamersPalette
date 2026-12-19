<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** What the atlas extraction read from one world record: places, facts and issues, each with its quote. */
class WorldGeographyRecord extends Model
{
    public const READ = 'read';

    public const FAILED = 'failed';

    protected $table = 'studio_world_geography_records';

    protected $fillable = ['record_key', 'fingerprint', 'status', 'extraction', 'contract', 'model', 'passes', 'cost', 'error', 'read_at'];

    protected function casts(): array
    {
        return ['extraction' => 'array', 'passes' => 'integer', 'cost' => 'float', 'read_at' => 'immutable_datetime'];
    }

    public function world(): BelongsTo
    {
        return $this->belongsTo(World::class);
    }

    public function scopeRead(Builder $query): void
    {
        $query->where('status', self::READ);
    }

    public function isRead(): bool
    {
        return $this->status === self::READ;
    }

    public function reading(): BelongsTo
    {
        return $this->belongsTo(WorldGeographyReading::class, 'reading_id');
    }

    /**
     * Saves the reading the extraction has filled in and appends it to the record's history in
     * the same transaction. A failed read is history too, but the current row keeps pointing at
     * the last accepted reading. $cost is what this read cost; the record keeps the running total.
     */
    public function saveReading(float $cost): void
    {
        DB::transaction(function () use ($cost): void {
            $this->save();
            $reading = WorldGeographyReading::create([
                'world_id' => $this->world_id, 'record_key' => $this->record_key, 'fingerprint' => $this->fingerprint,
                'status' => $this->status, 'extraction' => $this->isRead() ? $this->extraction : null,
                'extraction_hash' => $this->isRead() ? WorldGeographyReading::hashExtraction($this->extraction) : null,
                'contract' => $this->contract, 'model' => $this->model, 'passes' => $this->passes, 'cost' => $cost,
                'error' => $this->error, 'read_at' => $this->isRead() ? $this->read_at : null, 'created_at' => now(),
            ]);
            if ($this->isRead()) {
                $this->forceFill(['reading_id' => $reading->id])->save();
            }
        });
    }

    /**
     * Makes sure the stored reading has its history row, appending one when an earlier write
     * did not go through saveReading(). Cost is unknown for such a row and recorded as zero.
     */
    public function ensureHistory(): void
    {
        $hash = WorldGeographyReading::hashExtraction($this->extraction);
        $reading = $this->reading;
        if ($reading && $reading->fingerprint === $this->fingerprint && $reading->extraction_hash === $hash) {
            return;
        }
        DB::transaction(function () use ($hash): void {
            $reading = WorldGeographyReading::create([
                'world_id' => $this->world_id, 'record_key' => $this->record_key, 'fingerprint' => $this->fingerprint,
                'status' => self::READ, 'extraction' => $this->extraction, 'extraction_hash' => $hash,
                'contract' => $this->contract, 'model' => $this->model, 'passes' => $this->passes, 'cost' => 0,
                'read_at' => $this->read_at, 'created_at' => now(),
            ]);
            $this->forceFill(['reading_id' => $reading->id])->saveQuietly();
        });
        $this->unsetRelation('reading');
    }

    /** The record left the world: history says so, and the current reading goes. */
    public function retire(): void
    {
        DB::transaction(function (): void {
            WorldGeographyReading::create([
                'world_id' => $this->world_id, 'record_key' => $this->record_key, 'fingerprint' => $this->fingerprint,
                'status' => WorldGeographyReading::REMOVED, 'extraction' => null, 'extraction_hash' => null,
                'contract' => $this->contract, 'model' => $this->model, 'passes' => $this->passes, 'cost' => 0,
                'created_at' => now(),
            ]);
            $this->delete();
        });
    }
}
