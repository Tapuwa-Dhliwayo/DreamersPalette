<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One reading of one world record, kept for good so a map can name what it was built from. */
class WorldGeographyReading extends Model
{
    public const REMOVED = 'removed';

    protected $table = 'studio_world_geography_readings';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['extraction' => 'array', 'passes' => 'integer', 'cost' => 'float', 'read_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Geography readings are retained.'));
        static::deleting(fn () => throw new LogicException('Geography readings are retained.'));
    }

    /**
     * MySQL reorders JSON keys on storage, so the extraction is hashed in a canonical form
     * (keys sorted at every level, list order kept) that survives a database round trip.
     */
    public static function hashExtraction(?array $extraction): ?string
    {
        if ($extraction === null) {
            return null;
        }
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', json_encode($canonical($extraction), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** The reading in the shape the atlas compiler reads, without touching the current record. */
    public function asRecord(): WorldGeographyRecord
    {
        $record = new WorldGeographyRecord;
        $record->forceFill([
            'world_id' => $this->world_id, 'reading_id' => $this->id, 'record_key' => $this->record_key, 'fingerprint' => $this->fingerprint,
            'status' => $this->status, 'extraction' => $this->extraction, 'contract' => $this->contract, 'model' => $this->model,
            'passes' => $this->passes, 'read_at' => $this->read_at,
        ]);

        return $record;
    }
}
