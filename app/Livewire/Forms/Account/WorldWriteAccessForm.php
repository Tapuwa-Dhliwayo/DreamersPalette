<?php

namespace App\Livewire\Forms\Account;

use App\Models\ExternalWorldCapability;
use App\Models\User;
use App\Models\World;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Form;

class WorldWriteAccessForm extends Form
{
    public string $client = '';

    public string $world = '';

    public function grantCapability(User $author, string $capability): void
    {
        $fields = $this->validate(['client' => 'required|uuid']);
        match ($capability) {
            ExternalWorldCapability::CREATE_WORLD => Gate::forUser($author)->authorize('create', World::class),
            ExternalWorldCapability::EDIT_PERSONAL_NAMING => Gate::forUser($author)->authorize('worlds.update'),
        };
        DB::transaction(function () use ($author, $fields, $capability): void {
            $this->requireConnectedClient($author, $fields['client']);
            $author->externalWorldCapabilities()->firstOrCreate(['client_id' => $fields['client'], 'capability' => $capability]);
        });
    }

    public function grant(User $author): void
    {
        $fields = $this->validate(['client' => 'required|uuid', 'world' => 'required|integer|min:1']);
        DB::transaction(function () use ($author, $fields): void {
            $world = World::withTrashed()->whereKey($fields['world'])->lockForUpdate()->firstOrFail();
            Gate::forUser($author)->authorize($world->trashed() ? 'restore' : 'update', $world);
            $this->requireConnectedClient($author, $fields['client']);
            $author->externalWorldGrants()->firstOrCreate(['client_id' => $fields['client'], 'world_id' => $world->id]);
        });
    }

    private function requireConnectedClient(User $author, string $client): void
    {
        $author->tokens()->where('client_id', $client)
            ->where('revoked', false)->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
    }
}
