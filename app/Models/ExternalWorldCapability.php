<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalWorldCapability extends Model
{
    public const CREATE_WORLD = 'create_world';

    public const EDIT_PERSONAL_NAMING = 'edit_personal_naming';

    protected $table = 'account_external_world_capabilities';

    public $timestamps = false;

    protected $fillable = ['client_id', 'capability'];

    public static function allows(User $author, string $capability): bool
    {
        $client = ExternalWorldGrant::clientId($author);

        return $client && $author->externalWorldCapabilities()->where('client_id', $client)->where('capability', $capability)->exists();
    }
}
