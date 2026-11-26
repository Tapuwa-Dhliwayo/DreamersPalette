<?php

namespace App\Models;

use App\Models\Concerns\HasPreciseTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Profile extends Model
{
    use HasPreciseTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'publishing_profiles';

    protected $hidden = ['source_uuid', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'];

    protected $fillable = ['display_name', 'bio', 'avatar_url'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'created_at' => 'immutable_datetime', 'two_factor_confirmed_at' => 'immutable_datetime', 'last_opened' => 'array'];
    }

    /**
     * Merge where the author now is into last_opened (keys: world_id, world_section).
     * A null value clears that key, e.g. when a world is opened from a book with no world.
     */
    public function rememberOpened(array $place): void
    {
        $merged = array_filter([...($this->last_opened ?? []), ...$place], fn ($value) => $value !== null);
        if ($merged === ($this->last_opened ?? [])) {
            return;
        }
        $this->last_opened = $merged;
        $this->saveQuietly();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
