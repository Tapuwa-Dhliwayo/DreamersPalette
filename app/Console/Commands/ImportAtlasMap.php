<?php

namespace App\Console\Commands;

use App\Http\Requests\Studio\SaveAtlasMapRequest;
use App\Models\World;
use App\Models\WorldMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;

class ImportAtlasMap extends Command
{
    protected $signature = 'studio:import-atlas {world : World id} {definition : Folder under resources/atlas/worlds, such as asprino-9} {--state= : Path to an exported atlas state or world file} {--title= : Map title, defaulting to the definition name}';

    protected $description = 'Create an atlas map on a world from a packaged world definition and an optional exported state';

    public function handle(): int
    {
        $world = World::find($this->argument('world'));
        if (! $world) {
            $this->error('No such world.');

            return self::FAILURE;
        }
        try {
            $definition = $this->definition($this->argument('definition'));
            $state = $this->option('state') ? $this->state($this->option('state')) : null;
        } catch (JsonException|\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $title = $this->option('title') ?: $definition['name'];
        $map = DB::transaction(function () use ($world, $title, $definition, $state): WorldMap {
            World::whereKey($world->id)->lockForUpdate()->firstOrFail();

            return WorldMap::importAtlas($world, $title, $definition, $state, $world->author_id);
        });
        $this->info("Created atlas map {$map->id} on world {$world->id}. Open it in the studio and save once to generate its image.");

        return self::SUCCESS;
    }

    private function definition(string $name): array
    {
        $folder = resource_path('atlas/worlds/'.basename($name));
        if (! is_file("{$folder}/world.json")) {
            throw new \RuntimeException("No packaged definition named {$name}.");
        }
        $definition = $this->readJson("{$folder}/world.json");
        foreach (['rules', 'anchors'] as $part) {
            if (is_file("{$folder}/{$part}.json")) {
                $definition[$part] = $this->readJson("{$folder}/{$part}.json");
            }
        }

        $this->checkShape($definition, $name);

        return $definition;
    }

    /** A light check that a definition has the parts the engine cannot open without. */
    private function checkShape(array $definition, string $name): void
    {
        match ($definition['kind'] ?? null) {
            'multi-realm' => $this->checkMultiRealmShape($definition, $name),
            'system' => $this->checkSystemShape($definition, $name),
            default => null,
        };
    }

    private function checkSystemShape(array $definition, string $name): void
    {
        $bodies = $definition['system']['bodies'] ?? [];
        $problem = match (true) {
            blank($definition['seed'] ?? null) => 'it needs a seed',
            empty($definition['views']) => 'it needs a view',
            collect($bodies)->contains(fn ($body) => blank($body['name'] ?? null)) => 'every named body needs a name',
            collect($bodies)->pluck('id')->filter()->duplicates()->isNotEmpty() => 'body ids must be distinct',
            default => null,
        };
        if ($problem) {
            throw new \RuntimeException("The packaged definition {$name} cannot be opened: {$problem}.");
        }
    }

    private function checkMultiRealmShape(array $definition, string $name): void
    {
        $realms = collect($definition['realms'] ?? [])->pluck('id')->filter()->values();
        $landmasses = $definition['anchors']['landmasses'] ?? [];
        $problem = match (true) {
            ($definition['format'] ?? null) !== 3 => 'its format must be 3',
            $realms->isEmpty() || $realms->duplicates()->isNotEmpty() => 'it needs one or more realms with distinct ids',
            $landmasses === [] && ! isset($definition['rules']['topology']) => 'anchors.landmasses lists no landmasses',
            collect($landmasses)->contains(fn ($landmass) => ! $realms->contains($landmass['realm'] ?? null) || empty($landmass['role'])) => 'every landmass needs a role and one of its realms',
            default => null,
        };
        if ($problem) {
            throw new \RuntimeException("The packaged definition {$name} cannot be opened: {$problem}.");
        }
    }

    private function state(string $path): array
    {
        $file = $this->readJson($path);
        $state = isset($file['format']) ? ($file['state'] ?? []) : $file;
        $problem = SaveAtlasMapRequest::problemWith(json_encode($state));
        if ($problem) {
            throw new \RuntimeException($problem);
        }

        return $state;
    }

    private function readJson(string $path): array
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException("Could not read {$path}.");
        }

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }
}
