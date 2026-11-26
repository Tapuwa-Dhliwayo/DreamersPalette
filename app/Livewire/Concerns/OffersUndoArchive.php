<?php

namespace App\Livewire\Concerns;

use Flux\Flux;
use Illuminate\Database\Eloquent\Model;

trait OffersUndoArchive
{
    /**
     * The undo goes back through the component's own restore method, so it is authorised and
     * revision-checked exactly like the archive was. $arguments must carry the post-archive revision.
     */
    protected function offerUndo(Model $record, string $restoreMethod, array $arguments): void
    {
        $name = $record->name ?? $record->title ?? $record->label;
        $text = filled($name) ? "Archived ‘{$name}’." : 'Archived.';

        Flux::toast(
            text: $text,
            variant: 'success',
            duration: 8000,
            action: ['label' => 'Undo', 'event' => 'undo-archive', 'params' => ['method' => $restoreMethod, 'arguments' => $arguments]],
        );
    }
}
