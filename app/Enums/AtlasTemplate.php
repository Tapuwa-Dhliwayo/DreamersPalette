<?php

namespace App\Enums;

use Illuminate\Support\Str;

enum AtlasTemplate: string
{
    case Planet = 'planet';
    case System = 'system';
    case City = 'city';
    case MultiRealm = 'multi-realm';

    public function label(): string
    {
        return match ($this) {
            self::Planet => 'Planet',
            self::System => 'Planetary system',
            self::City => 'City',
            self::MultiRealm => 'Multi-realm world',
        };
    }

    /** The generator definition for a new map; the engine fills in everything else on first open. */
    public function definition(string $title, ?string $seed): array
    {
        $definition = json_decode(file_get_contents(resource_path("atlas/templates/{$this->value}.json")), true, 512, JSON_THROW_ON_ERROR);
        $definition['id'] = (Str::slug($title) ?: 'map').'-'.Str::lower(Str::random(6));
        $definition['name'] = $title;
        $definition['seed'] = filled($seed) ? $seed : $definition['seedWords'][array_rand($definition['seedWords'])].'-'.random_int(1000, 9999);

        return match ($this) {
            self::Planet, self::System, self::City => $this->withViewTitles($definition, $title),
            self::MultiRealm => $this->withRealmTitles($definition, $title),
        };
    }

    /** Each view of a single-surface template carries the map's title. */
    private function withViewTitles(array $definition, string $title): array
    {
        $definition['views'] = array_map(fn (array $view) => [...$view, 'title' => Str::upper($title)], $definition['views']);

        return $definition;
    }

    /** A multi-realm world derives its views from its realms, so the realms carry the titles. */
    private function withRealmTitles(array $definition, string $title): array
    {
        $definition['realms'] = array_map(fn (array $realm) => [...$realm, 'title' => Str::upper($title).' · '.Str::upper($realm['label'])], $definition['realms']);

        return $definition;
    }
}
