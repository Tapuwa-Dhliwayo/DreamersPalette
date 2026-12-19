<?php

namespace App\Livewire\Studio\Worlds;

use App\Enums\AtlasTemplate;
use App\Enums\MapVersionKind;
use App\Livewire\Concerns\OffersUndoArchive;
use App\Livewire\Forms\Worlds\AtlasMapForm;
use App\Livewire\Forms\Worlds\MapForm;
use App\Models\World;
use App\Models\WorldMap;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

#[Layout('layouts.studio')]
class Maps extends Component
{
    use OffersUndoArchive;
    use WithFileUploads;

    public World $world;

    public MapForm $form;

    public AtlasMapForm $atlasForm;

    public bool $creatingAtlas = false;

    #[Url]
    public ?int $selected = null;

    #[Url]
    public string $kind = '';

    public bool $archived = false;

    public bool $editing = false;

    public string $notice = '';

    #[Locked]
    public ?int $editingId = null;

    #[Url]
    public ?int $version = null;

    public function mount(World $world): void
    {
        $this->authorize('view', $world);
        $this->world = $world;
        auth()->user()->profile?->rememberOpened(['world_id' => $world->id, 'world_section' => 'maps']);
    }

    public function isAtlasView(): bool
    {
        return match ($this->kind) {
            'atlas' => true,
            default => false,
        };
    }

    private function listedMaps()
    {
        return $this->isAtlasView() ? $this->world->atlasMaps() : $this->world->maps();
    }

    public function select(int $id): void
    {
        $this->authorize('view', $this->world);
        $this->selected = $this->world->maps()->withTrashed()->findOrFail($id)->id;
        $this->version = null;
    }

    public function edit(?int $id = null): void
    {
        $this->authorize('update', $this->world);
        $this->form->reset();
        $this->resetValidation();
        $this->editingId = $id;
        if ($id) {
            $map = $this->world->maps()->findOrFail($id);
            $this->form->fill([...$map->only(['title', 'unit', 'width_units', 'width_px', 'height_px', 'pins', 'journey', 'revision']), 'notes_md' => $map->notes_md ?? '']);
        }
        $this->editing = true;
    }

    public function newAtlas(): void
    {
        $this->authorize('update', $this->world);
        $this->atlasForm->reset();
        $this->resetValidation();
        $this->creatingAtlas = true;
    }

    public function createAtlas(AtlasCompiler $compiler)
    {
        $this->authorize('update', $this->world);
        $fields = $this->atlasForm->fields($this->settlements());
        $city = $fields['settlement'] === null ? null : $this->cityFromRecords($compiler, $fields);
        $map = DB::transaction(function () use ($fields, $city): WorldMap {
            World::whereKey($this->world->id)->lockForUpdate()->firstOrFail();

            return $city === null
                ? WorldMap::createAtlas($this->world, $fields['title'], $fields['template'], $fields['seed'], auth()->id())
                : WorldMap::buildFromWorld($this->world, $city['title'], $city['definition'], $city['source'], auth()->id());
        });

        return $this->redirectRoute('studio.world.map.atlas', ['world' => $this->world, 'map' => $map->id]);
    }

    /** A city laid out from what the records say about one settlement. */
    private function cityFromRecords(AtlasCompiler $compiler, array $fields): array
    {
        $name = $this->settlements()[$fields['settlement']];
        $seed = filled($fields['seed']) ? $fields['seed'] : Str::slug($name).'-'.random_int(1000, 9999);
        $compiled = $compiler->city($this->world, $fields['settlement'], $seed);
        if ($compiled === null) {
            throw ValidationException::withMessages(['atlasForm.settlement' => "{$name} has not been read as a settlement yet."]);
        }
        $title = filled($fields['title']) ? $fields['title'] : $name;
        $compiled['definition']['name'] = $title;
        $compiled['definition']['views'] = array_map(fn (array $view): array => [...$view, 'title' => Str::upper($title)], $compiled['definition']['views']);

        return [...$compiled, 'title' => $title];
    }

    /** The settlements the records have read, by entry id, for drawing one as a city. */
    private function settlements(): array
    {
        $extraction = app(GeographyExtraction::class);
        $readings = $extraction->currentReadings($this->world);
        if ($readings->isEmpty()) {
            return [];
        }

        return Cache::remember("atlas-settlements:{$this->world->id}:{$extraction->sourceFingerprint($readings)}", now()->addDay(),
            fn (): array => app(AtlasCompiler::class)->settlements($this->world, $readings));
    }

    public function addPin(float $x = 50, float $y = 50): void
    {
        $this->authorize('update', $this->world);
        if (count($this->form->pins) < 300) {
            $this->form->pins[] = ['key' => (string) Str::uuid(), 'name' => '', 'entry_id' => null, 'x' => round(max(0, min(100, $x)), 2), 'y' => round(max(0, min(100, $y)), 2)];
        }
    }

    public function updatedForm(mixed $value, string $key): void
    {
        if (preg_match('/^pins\.([0-9]+)\.entry_id$/', $key, $match) && $value) {
            $this->authorize('update', $this->world);
            $location = $this->world->entries()->findOrFail((int) $value);
            $this->form->pins[(int) $match[1]]['name'] = $location->name;
        }
    }

    public function removePin(int $index): void
    {
        $this->authorize('update', $this->world);
        if (! isset($this->form->pins[$index])) {
            return;
        }
        $key = $this->form->pins[$index]['key'];
        array_splice($this->form->pins, $index, 1);
        $this->form->journey = array_values(array_filter($this->form->journey, fn ($stop) => $stop !== $key));
    }

    public function addStop(): void
    {
        $this->authorize('update', $this->world);
        if (count($this->form->journey) < 500) {
            $this->form->journey[] = '';
        }
    }

    public function removeStop(int $index): void
    {
        $this->authorize('update', $this->world);
        if (array_key_exists($index, $this->form->journey)) {
            array_splice($this->form->journey, $index, 1);
        }
    }

    public function save(): void
    {
        $this->authorize('update', $this->world);
        $fields = $this->form->fields();
        $editingAtlas = $this->editingId && $this->world->maps()->findOrFail($this->editingId)->isAtlas();
        $newPath = null;
        try {
            if ($this->form->image && ! $editingAtlas) {
                $newPath = $this->form->image->store('studio-maps', 'local');
                if (! $newPath) {
                    throw new \RuntimeException('Map image could not be saved.');
                }
                [$width, $height] = getimagesize(Storage::disk('local')->path($newPath));
                $fields = [...$fields, 'image_path' => $newPath, 'width_px' => $width, 'height_px' => $height];
            }
            DB::transaction(function () use ($fields): void {
                World::whereKey($this->world->id)->lockForUpdate()->firstOrFail();
                $map = $this->editingId ? $this->world->maps()->lockForUpdate()->findOrFail($this->editingId) : null;
                $retained = collect($map?->pins ?? [])->pluck('entry_id')->filter()->all();
                foreach ($fields['pins'] as $pin) {
                    if ($pin['entry_id']) {
                        $entry = $this->world->referenceTarget('entry', $pin['entry_id'], in_array($pin['entry_id'], $retained));
                        if ($entry->type->key !== 'location') {
                            throw ValidationException::withMessages(['form.pins' => 'Link a location entry from this world.']);
                        }
                    }
                }
                $keys = array_column($fields['pins'], 'key');
                foreach ($fields['journey'] as $key) {
                    if (! in_array($key, $keys, true)) {
                        throw ValidationException::withMessages(['form.journey' => 'A journey stop was removed. Choose an existing pin.']);
                    }
                }
                if ($map?->isAtlas()) {
                    // The atlas PNG sets the canvas size.
                    $fields = Arr::except($fields, ['width_px', 'height_px']);
                }
                if ($map) {
                    $map->revise($fields, $this->form->revision, fn ($saved) => $saved->captureVersion(auth()->id(), MapVersionKind::Edit));
                } else {
                    $map = $this->world->maps()->create($fields);
                    $map->captureVersion(auth()->id(), MapVersionKind::Edit);
                }
                $this->selected = $map->id;
            });
        } catch (Throwable $exception) {
            if ($newPath) {
                Storage::disk('local')->delete($newPath);
            }
            throw $exception;
        }
        $this->editing = false;
        $this->version = null;
        $this->archived = false;
        $this->notice = 'Saved';
    }

    public function archiveRecord(int $id, int $revision, bool $archive): void
    {
        $this->authorize('update', $this->world);
        $map = $this->world->maps()->withTrashed()->findOrFail($id);
        $map->setArchived($archive, auth()->id(), $revision);
        if ($archive) {
            $this->offerUndo($map->refresh(), 'archiveRecord', [$id, $map->revision, false]);
        }
        $this->selected = $archive ? null : $id;
        $this->version = null;
        if (! $archive) {
            $this->archived = false;
        }
        $this->notice = $archive ? 'Archived' : 'Restored';
    }

    /** A restore in the history replaced the current atlas image. */
    #[On('atlas-map-changed')]
    public function refreshMap(): void {}

    public function render()
    {
        $this->authorize('view', $this->world);
        $maps = $this->listedMaps()->when($this->archived, fn ($query) => $query->onlyTrashed())->get();
        $map = $this->selected ? $this->world->maps()->withTrashed()->findOrFail($this->selected) : $maps->first();
        if ($map && ! $this->selected) {
            $this->selected = $map->id;
        }
        $viewMap = $map;
        if ($map && $this->version) {
            $snapshot = $map->versions()->findOrFail($this->version);
            $viewMap = (new WorldMap)->forceFill([...$snapshot->snapshot, 'id' => $map->id, 'revision' => $snapshot->revision]);
        }
        $retained = $this->editingId ? collect($this->world->maps()->find($this->editingId)?->pins ?? [])->pluck('entry_id')->filter()->all() : [];
        $locations = $this->world->entries()->withTrashed()->whereHas('type', fn ($query) => $query->where('key', 'location'))->where(fn ($query) => $query->whereNull('deleted_at')->orWhereIn('id', $retained))->get();

        return view('livewire.studio.worlds.maps', ['atlasView' => $this->isAtlasView(), 'archivedCount' => $this->listedMaps()->onlyTrashed()->count(), 'maps' => $maps, 'map' => $map, 'viewMap' => $viewMap, 'locations' => $locations, 'editingAtlas' => $this->editingId && $this->world->maps()->find($this->editingId)?->isAtlas(), 'atlasTemplates' => AtlasTemplate::cases(), 'settlements' => $this->creatingAtlas ? $this->settlements() : []]);
    }
}
