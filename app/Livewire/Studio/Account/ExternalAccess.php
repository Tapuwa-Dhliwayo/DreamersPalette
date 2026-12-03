<?php

namespace App\Livewire\Studio\Account;

use App\Livewire\Forms\Account\ExternalAccessForm;
use App\Livewire\Forms\Account\WorldWriteAccessForm;
use App\Models\ExternalWorldCapability;
use App\Models\World;
use App\Services\Exchange\AccountAccess;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.studio')]
#[Title('External access')]
class ExternalAccess extends Component
{
    public ExternalAccessForm $form;

    public WorldWriteAccessForm $writeAccess;

    public string $notice = '';

    public function mount(): void
    {
        $this->authorize('account.external-access');
        $this->form->load(auth()->user());
        $this->writeAccess->world = (string) (request()->integer('world') ?: '');
    }

    public function save(AccountAccess $access): void
    {
        $this->authorize('account.external-access');
        $user = auth()->user();
        $user->replaceExternalGrants($this->form->grants($access->selectable($user)));
        $this->form->load($user);
        $this->notice = 'Access saved. Connected clients see this from their next request.';
    }

    public function grantWorldWriting(): void
    {
        $this->authorize('account.external-access');
        abort_unless(config('studio.account_mcp_enabled'), 404);
        $this->writeAccess->grant(auth()->user());
        $this->notice = 'World edit access granted.';
    }

    public function grantWorldCreation(): void
    {
        $this->authorize('account.external-access');
        abort_unless(config('studio.account_mcp_enabled'), 404);
        $this->writeAccess->grantCapability(auth()->user(), ExternalWorldCapability::CREATE_WORLD);
        $this->notice = 'World creation access granted.';
    }

    public function grantPersonalNaming(): void
    {
        $this->authorize('account.external-access');
        abort_unless(config('studio.account_mcp_enabled'), 404);
        $this->writeAccess->grantCapability(auth()->user(), ExternalWorldCapability::EDIT_PERSONAL_NAMING);
        $this->notice = 'Personal naming edit access granted.';
    }

    public function revokeWorldCapability(int $grantId): void
    {
        $this->authorize('account.external-access');
        auth()->user()->externalWorldCapabilities()->whereKey($grantId)->firstOrFail()->delete();
        $this->notice = 'App access revoked.';
    }

    public function revokeWorldWriting(int $grantId): void
    {
        $this->authorize('account.external-access');
        auth()->user()->externalWorldGrants()->whereKey($grantId)->firstOrFail()->delete();
        $this->notice = 'World edit access revoked.';
    }

    public function revoke(string $clientId): void
    {
        $this->authorize('account.external-access');
        auth()->user()->revokeConnectedClient($clientId);
        $this->notice = 'Client disconnected.';
    }

    public function render(AccountAccess $access)
    {
        $this->authorize('account.external-access');
        $author = auth()->user();
        $enabled = config('studio.account_mcp_enabled');
        $clients = $enabled ? $author->connectedClients() : collect();
        $worlds = $enabled ? World::withTrashed()->where('author_id', $author->id)->orderBy('name')->get()
            ->filter(fn (World $world) => $author->can($world->trashed() ? 'restore' : 'update', $world))
            ->mapWithKeys(fn (World $world) => [$world->id => $world->name.($world->trashed() ? ' · Archived' : '')]) : collect();

        return view('livewire.studio.account.external-access', [
            'enabled' => $enabled,
            'selectable' => $access->selectable($author),
            'clients' => $clients,
            'editableWorlds' => $worlds,
            'capabilityGrants' => $enabled ? $author->externalWorldCapabilities()->get() : collect(),
            'writeGrants' => $enabled ? $author->externalWorldGrants()->orderBy('world_id')->get() : collect(),
        ]);
    }
}
