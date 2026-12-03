<?php

namespace App\Livewire\Forms\Account;

use App\Models\User;
use App\Models\World;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Form;

class WorldWriteAccessForm extends Form
{
    public string $client = '';

    public string $world = '';

    public function grant(User $author): void
    {
        $fields = $this->validate(['client' => 'required|uuid', 'world' => 'required|integer|min:1']);
        DB::transaction(function () use ($author, $fields): void {
            $world = World::whereKey($fields['world'])->lockForUpdate()->firstOrFail();
            Gate::forUser($author)->authorize('update', $world);
            $author->tokens()->where('client_id', $fields['client'])
                ->where('revoked', false)->where('expires_at', '>', now())->lockForUpdate()->firstOrFail();
            $author->externalWorldGrants()->firstOrCreate(['client_id' => $fields['client'], 'world_id' => $world->id]);
        });
    }
}
