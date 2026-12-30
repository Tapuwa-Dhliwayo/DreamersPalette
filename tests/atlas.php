<?php

use App\Http\Requests\Studio\SaveAtlasMapRequest;
use App\Models\AtlasReadingSet;
use App\Models\World;
use App\Models\WorldGeographyRecord;
use App\Services\Worldbuilding\AtlasCompiler;
use App\Services\Worldbuilding\GeographyExtraction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function checkAtlas(bool $passed, string $case): void
{
    if (! $passed) {
        fwrite(STDERR, "Failed: $case\n");
        exit(1);
    }
    echo "Passed: $case\n";
}

$compiler = app(AtlasCompiler::class);
// Optional local immutable reading sets. No canon is packaged with these tests.
if (isset($argv[1])) {
    foreach (array_slice($argv, 1) as $setId) {
        $set = AtlasReadingSet::findOrFail($setId);
        $original = World::findOrFail($set->world_id);
        $compile = fn () => $compiler->compile($original, 'comparison', $set->records());
        $map = $compile();
        checkAtlas($map === $compile() && $map['definition'] !== null, 'stored set '.$setId.' deterministic compile');
        $rules = $map['definition']['rules'];
        $entities = collect($rules['entities']);
        if ($original->id === 1) {
            $frames = $rules['topology']['spaces'];
            checkAtlas(isset($frames[676],$frames[677]), 'separate physical spaces');
            foreach ([693, 694] as $id) {
                checkAtlas($entities->where('entryId', $id)->pluck('realm')->unique()->count() >= 2, 'shared identity '.$id);
            }
            $point = fn ($id) => $entities->firstWhere('entryId', $id)['position'];
            checkAtlas(abs($point(682)['y'] - ($point(679)['y'] + $point(680)['y']) / 2) < 12 && $point(682)['x'] < AtlasCompiler::W / 2, 'midway in the west');
            checkAtlas($point(678)['r'] > $point(680)['r'] && $point(678)['x'] > AtlasCompiler::W / 2 && $point(678)['y'] < AtlasCompiler::H / 2, 'relative scale and northeast position');
            if ($set->records()->contains(fn ($record) => isset($record->extraction['relief']))) {
                $land = collect($map['definition']['anchors']['landmasses'])->keyBy('id');
                $views = collect($map['definition']['realms'])->keyBy('id');
                checkAtlas($point(678)['r'] > 1.5 * max($point(679)['r'], $point(680)['r']), 'explicitly dominant scale survives chart fit');
                checkAtlas($point(679)['y'] - $point(680)['y'] > $point(679)['r'] + $point(680)['r'], 'space between western continental centres');
                checkAtlas($views->has('s693-undersea') && count($views['s693-undersea']['chartAreas']) > 1, 'marine relief includes multiple regions');
                checkAtlas($land->has('scatter-s677-surface') && ! $land->has('scatter-s676-surface'), 'unnamed islands confined to the attested host');
                $members = collect($land['e681-s676-sky']['members']);
                checkAtlas($members->where('archetype', 'high-main')->count() === 8 && $members->count() === 20, 'continental and smaller island classes remain separate');
            }
        }
        if ($original->id === 2) {
            checkAtlas($entities->contains('entryId', 69) && $entities->contains('entryId', 30) && $entities->contains('entryId', 58) && $entities->contains('entryId', 506), 'inland sea, ports and land groups retained');
            checkAtlas(count($map['definition']['realms']) >= 3, 'existing vertical layers retained');
        }
    }
}

config(['database.default' => 'atlas_test', 'database.connections.atlas_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
foreach (['entries', 'calendars'] as $table) {
    DB::statement("create table studio_world_$table (id integer, world_id integer, name text, deleted_at text)");
}
$world = new World(['name' => 'Fixture']);
$world->id = 1;
foreach (range(1, 40) as $id) {
    DB::table('studio_world_entries')->insert(['id' => $id, 'world_id' => 1, 'name' => "Site $id"]);
}
$compile = function (array $nodes, array $edges = [], ?array $previous = null) use ($compiler, $world) {
    $readings = new Collection;
    foreach ($nodes as $id => $node) {
        [$kind,$layer,$state,$motion] = array_pad((array) $node, 4, null);
        $place = ['entry' => $id, 'kind' => $kind, 'layer' => $layer, 'nature' => 'physical', 'space' => in_array($kind, ['realm', 'planet'], true), 'settlement' => $kind === 'settlement' ? 'city' : null, 'state' => $state ?? 'current', 'motion' => $motion, 'quote' => 'Fixture'];
        $facts = [];
        foreach ($edges as $edge) {
            [$subject,$type,$object,$value,$second_object,$space,$state,$layer,$number] = array_pad($edge, 9, null);
            if ($id === $subject) {
                $facts[] = compact('subject', 'type', 'object', 'value', 'second_object', 'space', 'state', 'layer') + ['quote' => 'Fixture', 'number' => $number];
            }
        }
        $readings[] = (new WorldGeographyRecord)->forceFill(['contract' => 'v7', 'record_key' => "entry:$id", 'extraction' => ['places' => [$place], 'facts' => $facts, 'issues' => []]]);
    }

    return $compiler->compile($world, 'repeat', $readings, previous: $previous);
};
$ordinary = $compile([1 => 'continent', 2 => 'island'], [[2, 'direction_from', 1, 'east']]);
checkAtlas(array_column($ordinary['definition']['realms'], 'id') === ['s0-surface'], 'single conventional world');
$deepNodes = [1 => 'continent'] + array_fill(2, 25, 'region') + [27 => 'settlement'];
$deepEdges = array_map(fn (int $id) => [$id, 'inside', $id - 1], range(2, 27));
$deep = $compile($deepNodes, $deepEdges);
checkAtlas(($deep['definition']['anchors']['landmasses'][0]['settlements'][0]['id'] ?? null) === 'e27-s0-surface', 'settlement reaches its land through 25 nested regions');
$nodes = [1 => 'planet', 2 => 'realm', 3 => 'realm', 4 => ['continent', 'sky'], 5 => ['continent', 'sky'], 6 => 'ocean', 7 => 'gateway', 8 => ['settlement', 'undersea'], 9 => ['island', 'sky', 'historical'], 10 => ['island', null, 'current', 'mobile'], 11 => 'region'];
$edges = [[2, 'inside', 1], [3, 'inside', 1], [4, 'inside', 2], [5, 'inside', 3], [6, 'shared_between', 2, null, 3], [7, 'inside', 2], [7, 'connection', 3, 'realm_crossing'], [8, 'inside', 6], [9, 'inside', 3], [10, 'inside', 2], [10, 'position', null, 'first'], [10, 'position', null, 'second']];
$map = $compile($nodes, $edges);
$definition = $map['definition'];
$graph = $definition['rules']['topology'];
checkAtlas($map === $compile($nodes, $edges), 'repeatable layout and evidence');
checkAtlas(count($graph['spaces']) === 3 && $graph['parents'][2] === [1], 'nested realms on one planet');
checkAtlas(count(array_filter($definition['realms'], fn ($r) => $r['layer'] === 'Sky')) === 2, 'independent sky layers');
checkAtlas($graph['memberships'][6] === [2, 3] && $graph['memberships'][8] === [2, 3], 'shared ocean and inherited submerged city');
checkAtlas(count($graph['links']) === 1, 'gateway between independent spaces');
checkAtlas(count(array_filter($graph['facts'], fn ($f) => $f['type'] === 'position')) === 2 && collect($definition['rules']['entities'])->where('entryId', 10)->count() === 1, 'mobile island one snapshot');
checkAtlas(array_column($map['report']['not_drawn'], 'entry') === [9, 11, 1], 'historical land, empty parent and unresolved membership withheld');
$cloud = $compile([1 => ['continent', 'sky'], 2 => ['island', 'sky']]);
checkAtlas(count($cloud['definition']['realms']) === 1 && $cloud['definition']['realms'][0]['layer'] === 'Sky', 'only floating geography');
$sea = $compile([1 => 'ocean', 2 => ['settlement', 'undersea']], [[2, 'inside', 1]]);
checkAtlas(! $sea['definition']['anchors']['landmasses'] && $sea['report']['drawn'] === 2, 'ocean and submerged city without land');
$many = $compile([1 => 'realm', 2 => 'realm', 3 => 'realm', 4 => 'realm', 5 => ['island', 'mist']], [[5, 'inside', 1], [5, 'inside', 2], [5, 'inside', 3], [5, 'inside', 4]]);
checkAtlas(count($many['definition']['realms']) === 4, 'four shared manifestations without a surface');
$relative = [1 => 'realm', 2 => 'continent', 3 => 'continent'];
$directions = [[2, 'inside', 1], [3, 'inside', 1], [2, 'direction_from', 3, 'west']];
$layout = $compile($relative, $directions);
$entities = $layout['definition']['rules']['entities'];
checkAtlas($entities['e2-s1-surface']['position']['x'] < $entities['e3-s1-surface']['position']['x'], 'pure relative directions');
$compatible = $compile($relative, [...$directions, [2, 'direction_from', 3, 'north'], [2, 'direction_from', 3, 'east', null, null, 'historical']]);
checkAtlas(! collect($compatible['report']['issues'])->contains('type', 'contradiction'), 'complementary directions and historical differences');
$conflict = $compile($relative, [...$directions, [2, 'direction_from', 3, 'east']]);
checkAtlas(collect($conflict['report']['issues'])->contains('type', 'contradiction'), 'opposing directions');
$cycle = $compile([1 => 'region', 2 => 'region'], [[1, 'inside', 2], [2, 'inside', 1]]);
checkAtlas(! $cycle['definition'] && count($cycle['report']['not_drawn']) === 2, 'cyclic containment');

$scoped = $compile([1 => 'realm', 2 => 'realm', 3 => 'island'], [[3, 'direction_in', 1, 'east', null, 1], [3, 'direction_in', 2, 'west', null, 2]]);
$points = $scoped['definition']['rules']['entities'];
checkAtlas($points['e3-s1-surface']['position']['x'] > 1024 && $points['e3-s2-surface']['position']['x'] < 1024, 'opposite local directions without collision');
$seam = $compile([1 => 'continent'], [[1, 'geography', null, 'polar_continuity']]);
checkAtlas($seam['definition']['realms'][0]['wrap'] === 'y' && $seam['definition']['anchors']['landmasses'][0]['role'] === 'seam-continent', 'continuous polar topology');
$plain = $compile([1 => 'realm', 2 => 'territory', 3 => 'settlement'], [[2, 'inside', 1], [3, 'inside', 2]]);
checkAtlas(! $plain['definition']['anchors']['landmasses'], 'political identity does not create land');
$mix = $compile([1 => 'realm', 2 => 'realm', 3 => 'island', 4 => 'island'], [[3, 'inside', 1], [4, 'inside', 2]]);
$extra = $compile([1 => 'realm', 2 => 'realm', 3 => 'island', 4 => 'island', 5 => 'island'], [[3, 'inside', 1], [4, 'inside', 2], [5, 'inside', 1]]);
checkAtlas($mix['definition']['rules']['entities']['e4-s2-surface'] === $extra['definition']['rules']['entities']['e4-s2-surface'], 'change isolated to one space');

$nestedCycle = $compile([1 => 'realm', 2 => 'realm', 3 => 'continent'], [[1, 'inside', 2], [2, 'inside', 1], [3, 'inside', 2]]);
checkAtlas(! $nestedCycle['definition'] && count($nestedCycle['report']['not_drawn']) === 3, 'cyclic space hierarchy and dependent land withheld');
$bearings = $compile([1 => 'continent', 2 => 'island'], [[2, 'direction_from', 1, 'west'], [2, 'direction_from', 1, 'northwest']]);
checkAtlas(! collect($bearings['report']['issues'])->contains('type', 'contradiction') && count($bearings['definition']['rules']['topology']['facts']) === 2, 'conventional chart keeps both supporting bearings');

$crossing = $compile([1 => 'realm', 2 => 'realm', 3 => 'ocean', 4 => 'island', 5 => 'settlement'], [[1, 'connection', 3, 'realm_crossing'], [4, 'inside', 1], [4, 'inside', 3], [3, 'inside', 2], [5, 'inside', 3, null, null, 3]]);
checkAtlas(collect($crossing['definition']['rules']['entities'])->where('entryId', 3)->count() === 2, 'crossing with shared geography gives the medium a local manifestation');

$coast = [[1, 'geography', null, 'polar_continuity'], [1, 'inlet_count', null, null, null, null, null, null, 3], [1, 'geography', null, 'south_coast'], [1, 'geography', null, 'coastal_ridges']];
$southern = $compile([1 => 'continent'], $coast);
$shape = $southern['definition']['anchors']['landmasses'][0]['inlets'];
checkAtlas($shape['count'] === 3 && $shape['edge'] === 'south' && $shape['ridges'] && ! $shape['narrow'], 'independent coastal traits on the southern approach');
$split = $compile([1 => 'continent'], [...$coast, [1, 'geography', null, 'north_coast']]);
checkAtlas(! isset($split['definition']['anchors']['landmasses'][0]['inlets']) && ! empty($split['report']['unsupported']), 'ambiguous shore is reported without inventing a count per shore');
$channel = $compile($relative + [4 => 'archipelago'], [...$directions, [4, 'inside', 1], [4, 'between', 2, null, 3]]);
checkAtlas(collect($channel['definition']['rules']['canonChecks'])->contains('channel', true), 'a midpoint between continents needs water on both sides');
$mountain = [[2, 'inside', 1], [3, 'inside', 2], [3, 'direction_in', 2, 'east'], [4, 'inside', 3]];
$highlands = [1 => 'realm', 2 => 'continent', 3 => 'mountain_range', 4 => 'settlement'];
$cold = $compile($highlands, [...$mountain, [3, 'climate', null, 'cold']]);
$warm = $compile($highlands, [...$mountain, [3, 'climate', null, 'tropical']]);
$land = $cold['definition']['anchors']['landmasses'][0];
checkAtlas($land['climate']['rules'][0]['biome'] === 'ice' && $warm['definition']['anchors']['landmasses'][0]['climate']['rules'][0]['biome'] !== 'ice', 'local snow cover respects mountain climate');
checkAtlas($land['settlements'][0]['snap'] === 'land' && collect($cold['definition']['rules']['canonChecks'])->contains('type', 'settlementOn'), 'settlement in a mountain range stands on its continent');
$vent = $compile($highlands + [5 => 'volcano'], [...$mountain, [3, 'climate', null, 'cold'], [5, 'inside', 2]]);
checkAtlas($vent['definition']['anchors']['landmasses'][0]['climate']['rules'][0]['biome'] === 'volcanic slopes', 'local volcanic terrain takes precedence over a broader snow belt');

$bay = $compile([1 => 'continent', 2 => 'island'], [[2, 'inside', 1], [2, 'offshore_of', 1], [1, 'adjacent_to', 2]]);
$land = collect($bay['definition']['anchors']['landmasses'])->keyBy('id');
checkAtlas($land['e1-s0-surface']['bays'] === ['e2-s0-surface'] && $land['e2-s0-surface']['role'] === 'island', 'sheltered island retains its own physical outline');
checkAtlas(collect($bay['definition']['rules']['canonChecks'])->contains('type', 'shelteredIsland') && ! collect($bay['report']['issues'])->contains('type', 'layout'), 'shelter and sea access verified against terrain');
$open = $compile([1 => 'realm', 2 => 'continent', 3 => 'island'], [[2, 'inside', 1], [3, 'part_of', 2], [3, 'offshore_of', 2], [2, 'surrounds', 3, null, null, null, 'historical']]);
checkAtlas(! collect($open['definition']['rules']['canonChecks'])->contains('type', 'shelteredIsland'), 'membership and historical shelter do not enclose a modern offshore island');

$twoSeas = [1 => 'realm', 2 => 'realm', 3 => 'continent', 4 => 'continent', 5 => 'continent', 6 => ['archipelago', 'sky']];
$marine = $compile($twoSeas, [
    [3, 'inside', 1], [4, 'inside', 1], [5, 'inside', 2], [6, 'inside', 1],
    [3, 'connection', 4, 'sea_route'], [3, 'connection', 5, 'sea_route'],
    [6, 'geography', null, 'closed_route'], [6, 'island_count', null, null, null, null, null, null, 5],
]);
$views = collect($marine['definition']['realms'])->keyBy('id');
checkAtlas($views['s1-surface']['seaLinks'] === [['e3-s1-surface', 'e4-s1-surface']] && ! isset($views['s2-surface']['seaLinks']), 'sea routes are local to the projection containing both endpoints');
$mass = collect($marine['definition']['anchors']['landmasses'])->keyBy('id');
checkAtlas($mass['e3-s1-surface']['naturalRelief'] && $mass['e6-s1-sky']['behaviour'] === 'orbit' && count($mass['e6-s1-sky']['members']) === 5, 'independent relief and closed sky route');
checkAtlas(in_array('projection', $marine['definition']['layersOff'], true) && $marine['definition']['features']['motion'], 'optional sky projection and motion');
$pair = $compile([1 => 'realm', 2 => 'archipelago'], [
    [2, 'inside', 1], [2, 'geography', null, 'parallel_chains'], [2, 'geography', null, 'navigable_passage'],
    [2, 'chain_count', null, null, null, null, null, null, 2], [2, 'chain_direction', null, 'northwest'],
]);
$group = $pair['definition']['anchors']['landmasses'][0];
checkAtlas($group['morphology'] === 'parallel' && count($group['passage']) >= 2, 'paired chains preserve passage geometry');
$closed = $compile([1 => 'realm', 2 => 'archipelago'], [
    [2, 'inside', 1], [2, 'geography', null, 'broken_arc'], [2, 'geography', null, 'central_island'],
    [2, 'opening_direction', null, 'south'], [2, 'island_count', null, null, null, null, null, null, 9],
]);
$ring = $closed['definition']['anchors']['landmasses'][0];
checkAtlas($ring['opening'] === 'south' && count($ring['members']) === 9, 'broken ring respects a different entrance bearing and total');
$moving = $compile([1 => 'realm', 2 => 'island', 3 => 'island', 4 => 'island'], [
    [2, 'inside', 1], [3, 'inside', 1], [4, 'inside', 1], [4, 'geography', null, 'phasing'],
    [4, 'position', 2, 'west'], [4, 'position', 3, 'south'],
]);
$mobile = collect($moving['definition']['anchors']['landmasses'])->firstWhere('id', 'e4-s1-surface');
checkAtlas($mobile['behaviour'] === 'alternate' && count($mobile['positions']) === 2, 'two anchored sites produce only one mobile feature');
$save = fn ($point) => SaveAtlasMapRequest::problemWith(json_encode(['version' => 2, 'placements' => ['e4-s1-surface' => $point]]));
checkAtlas($save(['x' => 12, 'y' => 20]) === null && $save(['x' => -1, 'y' => 1]) && $save(['x' => 10, 'y' => 'unknown']), 'placement state rejects invalid coordinates');
$claim = ['type' => 'direction_from', 'object' => 3, 'value' => 'south', 'sources' => [['quote' => 'South of Site 2, across open water from Site 3.']]];
checkAtlas(! GeographyExtraction::supportsReconciliation($claim, [3 => 'Site 3']), 'a directional clause does not bind to a second reference');

$expanded = $compile([1 => 'continent', 2 => 'island', 3 => 'island'], [[2, 'direction_from', 1, 'east'], [3, 'direction_from', 1, 'west']], $ordinary['definition']);
foreach ([1, 2] as $id) {
    checkAtlas($ordinary['definition']['realms'][0]['layout'][$id] === $expanded['definition']['realms'][0]['layout'][$id], "unchanged site $id survives addition");
}
$measured = $compile([1 => 'continent'], [[1, 'diameter_km', null, null, null, null, null, null, 3000]]);
$chart = $measured['definition']['realms'][0];
checkAtlas(isset($chart['scale']) && abs($chart['scale']['kmPerUnit'] * 2 * $chart['layout'][1]['point']['r'] - 3000) < 0.1, 'chart scale preserves a measured diameter');
$history = $compile([1 => 'continent', 2 => ['island', 'sky', 'historical'], 3 => ['island', 'sky', 'historical']]);
$present = $history['definition'];
checkAtlas(count($present['rules']['past']) === 2 && count($present['rules']['entities']) === 1, 'two distinct past accounts excluded from present');
foreach ($present['rules']['past'] as $i => $period) {
    $past = $compiler->historicalView($world, $present, $i);
    checkAtlas(array_column($past['rules']['entities'], 'entryId') === [$period['entry']], 'past account '.$i.' isolated');
}
checkAtlas($compiler->historicalView($world, $present, 2) === null, 'unknown past account cannot fall through to current geography');

$airway = $compile([1 => ['archipelago', 'sky'], 2 => ['archipelago', 'sky'], 3 => ['sky_area', 'sky']], [
    [3, 'geography', null, 'corridor'], [3, 'direction_in', 1, 'east'], [3, 'direction_in', 2, 'west'],
]);
checkAtlas(count($airway['definition']['realms'][0]['corridors'][0]['stops'] ?? []) === 2
    && collect($airway['definition']['rules']['canonChecks'])->where('type', 'corridorStop')->count() === 2, 'local bearings on a sky corridor become separate waypoints');
$local = $compile([1 => 'continent', 2 => 'settlement', 3 => 'landmark'], [[2, 'inside', 1], [3, 'inside', 2], [3, 'direction_in', 2, 'west']]);
checkAtlas(($local['definition']['rules']['entities']['e3-s0-surface']['localSite']['bearing'][0] ?? 0) < 0, 'a local landmark retains its bearing from the snapped town');
