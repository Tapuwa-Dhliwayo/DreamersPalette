<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The exact readings an atlas build was compiled from. `hash` identifies the set inside this
 * database (record keys and history row ids); `fingerprint` identifies the same content on
 * any installation (record keys, record fingerprints and canonical extraction hashes).
 */
class AtlasReadingSet extends Model
{
    protected $table = 'studio_atlas_reading_sets';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['readings' => 'array', 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Reading sets are retained.'));
        static::deleting(fn () => throw new LogicException('Reading sets are retained.'));
    }

    /**
     * Records the readings a compile used as a set, reusing an identical earlier set. The records
     * are read again from the database, because the compiler may have added derived facts to its
     * in-memory copies; the set names what was stored.
     */
    public static function capture(World $world, Collection $records): self
    {
        $stored = WorldGeographyRecord::with('reading')->whereIn('id', $records->pluck('id'))->get();
        $stored->each->ensureHistory();
        $readings = WorldGeographyReading::whereIn('id', $stored->pluck('reading_id'))
            ->get(['id', 'record_key', 'fingerprint', 'extraction_hash'])->sortBy('record_key')->values();
        if ($readings->count() !== $records->count()) {
            throw new LogicException('A compiled reading has no stored history row.');
        }
        $hash = hash('sha256', $readings->map(fn (WorldGeographyReading $reading): string => "{$reading->record_key}:{$reading->id}")->implode("\n"));
        $fingerprint = hash('sha256', $readings->map(fn (WorldGeographyReading $reading): string => "{$reading->record_key}:{$reading->fingerprint}:{$reading->extraction_hash}")->implode("\n"));

        return self::firstOrCreate(['world_id' => $world->id, 'hash' => $hash], [
            'fingerprint' => $fingerprint, 'readings' => $readings->pluck('id')->all(), 'created_at' => now(),
        ]);
    }

    /** Whether these current records are exactly the readings this set captured. */
    public function matches(Collection $records): bool
    {
        $current = $records->pluck('reading_id')->sort()->values()->all();
        $captured = collect($this->readings)->sort()->values()->all();

        return ! in_array(null, $current, true) && $current === $captured;
    }

    /** The set's readings in the shape AtlasCompiler::compile() takes, ordered by record key. */
    public function records(): Collection
    {
        return WorldGeographyReading::whereIn('id', $this->readings)->get()
            ->sortBy('record_key')->values()->map->asRecord();
    }
}
