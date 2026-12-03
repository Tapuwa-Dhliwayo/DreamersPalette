<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\AccessToken;

class ExternalWorldGrant extends Model
{
    protected $table = 'account_external_world_grants';

    public $timestamps = false;

    protected $fillable = ['client_id', 'world_id'];

    public static function clientId(User $author): ?string
    {
        $token = $author->token();

        return $token instanceof AccessToken ? (string) $token->oauth_client_id : null;
    }
}
