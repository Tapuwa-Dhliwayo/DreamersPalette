<?php

namespace App\Services\Worldbuilding;

use App\Models\World;
use App\Models\WorldEntry;
use App\Models\WorldGeographyRecord;
use App\Models\WorldRelationship;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a world's records for the atlas: one record per request, several independent passes,
 * and only what enough passes agree on is stored. The model only copies facts out of prose;
 * every place, fact and issue is checked here against the world before it is kept, and the
 * stored result is what maps are compiled from, so opening or rebuilding a map never calls a model.
 */
class GeographyExtraction
{
    use Atlas\AuditsCoverage;

    private const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

    private const FACT_FIELDS = [
        'object' => [
            'member_of', 'shared_between', 'part_of', 'overlaps', 'crosses', 'surrounds', 'coastal_water',
            'embedded_in', 'detached_from', 'min_land_percent', 'max_land_percent', 'inside', 'direction_from',
            'distance_from', 'adjacent_to', 'larger_than', 'offshore_of', 'above', 'below', 'connection', 'orbits', 'between',
        ],
        'second_object' => ['between', 'shared_between'],
        'number' => ['island_count', 'continent_count', 'min_land_percent', 'max_land_percent', 'orbital_order', 'orbital_period_days'],
    ];

    private const DESCRIPTIONS = ['position', 'movement', 'shape', 'extent', 'biome', 'hazard', 'geology', 'vegetation'];

    private const DIRECTIONS = ['north', 'northeast', 'east', 'southeast', 'south', 'southwest', 'west', 'northwest', 'centre'];

    private const VALUES = [
        'direction_in' => self::DIRECTIONS,
        'direction_from' => self::DIRECTIONS,
        'distance_from' => ['near', 'far'],
        'size' => ['tiny', 'small', 'medium', 'large', 'vast'],
        'terrain' => ['grassland', 'forest', 'jungle', 'desert', 'mountains', 'hills', 'tundra', 'ice', 'swamp', 'volcanic', 'plateau', 'badlands', 'coast', 'farmland'],
        'climate' => ['arid', 'temperate', 'tropical', 'cold', 'polar', 'wet'],
        'elevation' => ['lowland', 'highland', 'subterranean'],
        'connection' => ['land_bridge', 'road', 'river', 'sea_route', 'entrance', 'underground_passage', 'realm_crossing', 'sky_route'],
        'geography' => [
            'independent_space', 'local_feature', 'dominant', 'extensive', 'scattered_islands', 'island_base',
            'closed_route', 'reef', 'ocean_current', 'basin', 'underworld', 'airborne',
            'homeland', 'sovereign', 'elongated', 'continental_extension', 'polar_extension', 'polar_continuity', 'archipelago', 'chain',
            'mobile', 'principal_island', 'island_region', 'cavern', 'network', 'corridor', 'transoceanic', 'uncharted',
            'shallow', 'deep', 'abyssal', 'submerged',
        ],
    ];

    private const SYMMETRIC = ['adjacent_to', 'connection', 'overlaps'];

    private const REPLY_TOKENS = 16000;

    private const LONG_REPLY_TOKENS = 48000;

    private const MAP_SOURCE_FORMAT = 19;

    private const RELIEF = 'relief-v1';

    private const COAST = 'coast-v2';

    private const RECONCILIATION = 'reconciliation-v1';

    private const COVERAGE = 'coverage-v1';

    public function isConfigured(): bool
    {
        return filled(config('atlas.openrouter_key'));
    }

    public function batchLeaseSeconds(): int
    {
        // The primary and four focused reviews can each occupy three pools with retries.
        return (int) config('atlas.timeout') * 15 + 60;
    }

    /** The world as the extraction sees it: the name index and every record, keyed entry:<id> or relationship:<id>. */
    public function records(World $world): array
    {
        $entries = $world->entries()->with('type')->reorder('id')->get();
        $index = $entries->map(fn (WorldEntry $entry): array => [
            'id' => $entry->id, 'type' => $entry->type->name, 'name' => $entry->name, 'aliases' => array_values($entry->aliases ?? []),
        ])->sort(fn (array $a, array $b): int => strcmp($a['name'], $b['name']))->values()->all();

        $records = [];
        foreach ($entries as $entry) {
            $records["entry:{$entry->id}"] = [
                'key' => "entry:{$entry->id}", 'type' => $entry->type->name, 'name' => $entry->name,
                'aliases' => array_values($entry->aliases ?? []), 'text' => $this->text($entry->notes_md),
            ];
        }
        foreach ($world->relationships()->reorder('id')->get() as $relationship) {
            /** @var WorldRelationship $relationship */
            $records["relationship:{$relationship->id}"] = [
                'key' => "relationship:{$relationship->id}", 'from' => $relationship->source_key, 'from_name' => $relationship->source_name,
                'to' => $relationship->target_key, 'to_name' => $relationship->target_name, 'label' => $relationship->displayLabel(),
                'text' => $this->text($relationship->notes_md),
            ];
        }

        return ['world' => $world->name, 'index' => $index, 'records' => $records];
    }

    /** Which records still need reading, and how far the world's reading has got. */
    public function progress(World $world): array
    {
        $canon = $this->records($world);
        $stored = $world->geographyRecords()->get()->keyBy('record_key');
        $pending = $this->pendingKeys($canon, $stored);
        $pendingIndex = array_flip($pending);

        return [
            'total' => count($canon['records']),
            'read' => $stored->filter(fn (WorldGeographyRecord $record): bool => $record->isRead() && ! isset($pendingIndex[$record->record_key]))->count(),
            'pending' => count($pending),
            'pending_keys' => $pending,
            'failed' => $stored->where('status', WorldGeographyRecord::FAILED)->count(),
            'last_read_at' => $stored->max('read_at'),
            'cost' => round($stored->sum('cost'), 4),
        ];
    }

    /** Only accepted readings of the live canon. Historical builds use their captured reading set. */
    public function currentReadings(World $world): Collection
    {
        $canon = $this->records($world);
        $stored = $world->geographyRecords()->orderBy('record_key')->get()->keyBy('record_key');
        $pending = array_flip($this->pendingKeys($canon, $stored));

        return $stored->filter(fn (WorldGeographyRecord $record): bool => isset($canon['records'][$record->record_key])
            && ! isset($pending[$record->record_key]))->values();
    }

    /** Version generated maps independently of the extraction contract and include the accepted readings. */
    public function sourceFingerprint(Collection $readings): string
    {
        $sources = $readings->map(fn (WorldGeographyRecord $record): array => [$record->record_key, $record->fingerprint, $record->extraction]);

        return hash('sha256', self::MAP_SOURCE_FORMAT."\n".$sources->toJson(JSON_THROW_ON_ERROR));
    }

    /**
     * Reads pending records, skipping the keys given. Rate-limited records stay pending.
     */
    public function readNext(World $world, int $limit, array $skip = [], array $refreshReconciliation = [], array $refreshCoverage = []): array
    {
        $lock = Cache::lock("atlas-geography-read:{$world->id}", $this->batchLeaseSeconds());
        if (! $lock->get()) {
            return ['attempted' => [], 'failed' => [], 'busy' => true, 'retry_at' => null];
        }

        try {
            $canon = $this->records($world);
            $stored = $world->geographyRecords()->get()->keyBy('record_key');
            $this->forgetRemoved($world, $canon, $stored);
            $pending = $this->pendingKeys($canon, $stored);
            if ($refreshCoverage || $refreshReconciliation) {
                // A targeted retry appends a new revision. Never edit the accepted reading in place.
                $names = $this->namesIndex($canon['index']);
                $pending = array_filter(array_unique([...$refreshReconciliation, ...$refreshCoverage]), function (string $key) use ($canon, $stored, $names, $refreshCoverage): bool {
                    $record = $stored->get($key);

                    $source = $canon['records'][$key] ?? null;
                    if (! $source || ! $record || ! $this->hasPrimary($record, $source, $names)) {
                        return false;
                    }
                    if (in_array($key, $refreshCoverage, true)) {
                        return isset($record->extraction['coverage']) || $this->needsCoverage($source, $record->extraction, $canon);
                    }

                    return isset($record->extraction['reconciliation']) && $this->selectedForReconciliation($source, $record->extraction);
                });
            }
            $keys = array_slice(array_values(array_diff($pending, $skip)), 0, $limit);
            $failed = [];
            ['outcomes' => $outcomes, 'retry_at' => $retryAt] = $this->readWithReviews($canon, $keys, $stored, $refreshReconciliation, $refreshCoverage);
            foreach ($outcomes as $key => $outcome) {
                $this->store($world, $stored->get($key), $key, $canon['records'][$key], $outcome);
                if ($outcome['error'] !== null) {
                    $failed[] = $key;
                }
            }

            return ['attempted' => array_keys($outcomes), 'failed' => $failed, 'busy' => false, 'retry_at' => $retryAt];
        } finally {
            $lock->release();
        }
    }

    private function pendingKeys(array $canon, $stored): array
    {
        $names = $this->namesIndex($canon['index']);

        return array_values(array_filter(array_keys($canon['records']), function (string $key) use ($canon, $stored, $names): bool {
            $record = $stored->get($key);
            $source = $canon['records'][$key];

            if (! $record?->isRead() || ! $this->hasPrimary($record, $source, $names)) {
                return true;
            }
            $reading = $record->extraction;

            return $this->needsRelief($reading) || $this->needsCoast($reading, $source)
                || $this->needsReconciliation($canon, $key, $reading) || $this->needsCoverage($source, $reading, $canon);
        }));
    }

    /** A deleted entry or relationship takes its reading with it, so its places leave the map. */
    private function forgetRemoved(World $world, array $canon, $stored): void
    {
        $gone = $stored->keys()->diff(array_keys($canon['records']));
        if ($gone->isNotEmpty()) {
            $world->geographyRecords()->whereIn('record_key', $gone)->lazyById()->each->retire();
        }
    }

    private function fingerprint(array $record): string
    {
        return hash('sha256', implode('|', [config('atlas.contract'), config('atlas.model'), config('atlas.provider'), json_encode($this->reasoningOptions()), json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]));
    }

    private function hasPrimary(WorldGeographyRecord $record, array $source, array $names): bool
    {
        $reading = $record->extraction;
        if (! $reading || $record->contract !== config('atlas.contract')
            || $record->fingerprint !== $this->fingerprint($source)) {
            return false;
        }

        // A place previously lacking an entry may now resolve to a named location.
        return ! collect($reading['issues'] ?? [])->contains(
            fn (array $issue): bool => $issue['type'] === 'place_without_entry' && isset($names[$this->mention($issue['mention'] ?? '')])
        );
    }

    private function needsCoast(array $reading, array $source): bool
    {
        $place = $reading['places'][0] ?? null;
        if (! $place || ($reading['coast']['contract'] ?? null) === self::COAST
            || "entry:{$place['entry']}" !== $source['key'] || $place['state'] !== 'current' || $place['nature'] !== 'physical') {
            return false;
        }

        $facts = [...$reading['facts'], ...($reading['relief']['facts'] ?? [])];
        foreach ($facts as $fact) {
            if ($fact['subject'] === $place['entry'] && $fact['type'] === 'geography' && $fact['value'] === 'polar_continuity') {
                return true;
            }
        }

        return preg_match('/\b(?:inlets?|fjords?|coves?|embayments?|indented coast(?:line)?s?)\b/iu', $source['text']) === 1;
    }

    private function needsRelief(array $reading): bool
    {
        return ! empty($reading['places']) && ($reading['relief']['contract'] ?? null) !== self::RELIEF;
    }

    private function missingLayer(array $reading): bool
    {
        $place = $reading['places'][0] ?? null;

        return ($place['nature'] ?? null) === 'physical' && ! isset($place['layer']) && collect($reading['facts'] ?? [])
            ->contains(fn ($fact) => $fact['subject'] === $place['entry'] && $fact['type'] === 'below' && ($fact['state'] ?? 'current') === 'current');
    }

    private function selectedForReconciliation(array $record, array $reading): bool
    {
        $place = $reading['places'][0] ?? null;
        if (! $place || $place['state'] !== 'current' || "entry:{$place['entry']}" !== $record['key']) {
            return false;
        }

        $text = $record['name'].' '.$record['text'];
        $island = preg_match('/\b(?:islands?|isles?|archipelagos?|islets?)\b/iu', $text);
        $multiple = preg_match('/\b(?:positions|locations|phas(?:es|ing)|unstable|shifting|seasonal|migration|routes?)\b/iu', $text);
        // A below relation with no extracted layer could refer to water, a
        // cavern or a lower tier in the air. Reconcile before inheriting the host.
        if ($this->missingLayer($reading)) {
            return true;
        }
        $selected = match ($place['kind']) {
            'island', 'archipelago' => true,
            'region', 'sea', 'ocean', 'area' => $island || $multiple,
            default => preg_match('/\b(?:positions|locations|phasing|descends?|ascends?|landings?)\b/iu', $text) && $island,
        };

        return $selected && $place['nature'] === 'physical';
    }

    private function needsReconciliation(array $canon, string $key, array $reading): bool
    {
        if (! $this->selectedForReconciliation($canon['records'][$key], $reading)) {
            return false;
        }
        $prior = $reading['reconciliation'] ?? [];

        return ($prior['contract'] ?? null) !== self::RECONCILIATION
            || ($prior['fingerprint'] ?? null) !== $this->contextHash($this->relatedEvidence($canon, $key, $reading));
    }

    /** Follow direct references in either direction and endpoint links, without sending unrelated entries. */
    private function relatedEvidence(array $canon, string $key, array $reading): array
    {
        $source = $canon['records'][$key];
        $focus = ['id' => (int) substr($key, 6), 'name' => $source['name']];
        if ($this->missingLayer($reading)) {
            $focus['question'] = 'Which surrounding medium does this place occupy? Check its interior and approach. Distinguish an underwater location (submerged), an underground location (subterranean), an exposed surface, or unknown. Cite the evidence from the focus record. Report uncertainty when it cannot be determined.';
        }
        $evidence = [$key => $source];
        $names = $this->referencePattern($source);
        foreach ($canon['records'] as $id => $record) {
            if (isset($record['from'])) {
                if (in_array($key, [$record['from'], $record['to']], true)) {
                    $evidence[$id] = $record;
                    foreach ([$record['from'], $record['to']] as $endpoint) {
                        $host = $canon['records'][$endpoint] ?? null;
                        if ($host && $host['type'] === $source['type']) {
                            $evidence[$endpoint] = $host;
                        }
                    }
                }

                continue;
            }
            if ($record['type'] === $source['type'] && (preg_match($names, $record['text'])
                || preg_match($this->referencePattern($record), $source['text']))) {
                $evidence[$id] = $record;
            }
        }
        $text = implode("\n", array_map(fn ($record) => $this->recordText($record), $evidence));
        $index = array_values(array_filter($canon['index'], fn (array $entry) => $entry['type'] === $source['type']
            && (isset($evidence["entry:{$entry['id']}"]) || preg_match($this->referencePattern($entry), $text))));

        return ['focus' => $focus, 'index' => $index, 'evidence' => $evidence];
    }

    private function referencePattern(array $entry): string
    {
        $terms = array_filter(array_map(fn ($name) => preg_quote($this->mention($name), '/'), [$entry['name'], ...$entry['aliases']]));

        return $terms ? '/(?<![\pL\pN])(?:'.implode('|', $terms).')(?![\pL\pN])/iu' : '/(?!)/';
    }

    private function contextHash(array $bundle): string
    {
        return hash('sha256', json_encode($bundle, JSON_THROW_ON_ERROR));
    }

    /** Each supplement has its own contract and can reuse an unchanged primary reading. */
    private function readWithReviews(array $canon, array $keys, Collection $stored, array $refreshReconciliation, array $refreshCoverage): array
    {
        $cached = [];
        $names = $this->namesIndex($canon['index']);
        foreach ($keys as $key) {
            $record = $stored->get($key);
            $source = $canon['records'][$key];
            if (! $record || ! $this->hasPrimary($record, $source, $names)) {
                continue;
            }
            $reading = $record->extraction;
            if (in_array($key, $refreshReconciliation, true) || in_array($key, $refreshCoverage, true)
                || $this->needsRelief($reading) || $this->needsCoast($reading, $source)
                || $this->needsReconciliation($canon, $key, $reading) || $this->needsCoverage($source, $reading, $canon)) {
                $cached[$key] = ['extraction' => $reading, 'cost' => 0, 'error' => null];
            }
        }
        ['outcomes' => $new, 'retry_at' => $retryAt] = $this->readRecords($canon, array_diff($keys, array_keys($cached)));
        $outcomes = $cached + $new;
        foreach (['relief' => self::RELIEF, 'coast' => self::COAST, 'reconciliation' => self::RECONCILIATION, 'coverage' => self::COVERAGE] as $role => $contract) {
            if ($retryAt) {
                break;
            }
            $targets = [];
            foreach ($outcomes as $key => $outcome) {
                if ($outcome['error']) {
                    continue;
                }
                $needed = match ($role) {
                    'reconciliation' => $this->needsReconciliation($canon, $key, $outcome['extraction'])
                        || (in_array($key, $refreshReconciliation, true) && $this->selectedForReconciliation($canon['records'][$key], $outcome['extraction'])),
                    'coverage' => in_array($key, $refreshCoverage, true)
                        || $this->needsCoverage($canon['records'][$key], $outcome['extraction'], $canon),
                    'relief' => $this->needsRelief($outcome['extraction']),
                    'coast' => $this->needsCoast($outcome['extraction'], $canon['records'][$key]),
                };
                if ($needed) {
                    $targets[] = $key;
                }
            }
            if (! $targets) {
                continue;
            }
            $input = $canon;
            if ($contract === self::RECONCILIATION) {
                foreach ($targets as $key) {
                    $input['records'][$key] = $this->relatedEvidence($canon, $key, $outcomes[$key]['extraction']);
                }
            }
            if ($contract === self::COVERAGE) {
                foreach ($targets as $key) {
                    $input['records'][$key]['gaps'] = array_keys($this->coverageGaps($canon['records'][$key], $outcomes[$key]['extraction'], $canon));
                }
            }
            $review = $this->readRecords($input, $targets, $contract);
            $retryAt = $review['retry_at'];
            foreach ($targets as $key) {
                $extra = $review['outcomes'][$key] ?? null;
                if (! $extra) {
                    unset($outcomes[$key]);

                    continue;
                }
                $outcomes[$key]['cost'] += $extra['cost'];
                if ($extra['error']) {
                    $outcomes[$key]['error'] = $extra['error'];

                    continue;
                }
                if ($contract === self::COVERAGE) {
                    $extra['extraction'] = $this->coverageAdditions($outcomes[$key]['extraction'], $extra['extraction']);
                }
                $outcomes[$key]['extraction'][$role] = [
                    'contract' => $contract, 'facts' => $extra['extraction']['facts'], 'issues' => $extra['extraction']['issues'],
                    ...($contract === self::COVERAGE ? ['places' => $extra['extraction']['places']] : []),
                    ...($contract === self::RECONCILIATION ? ['fingerprint' => $this->contextHash($input['records'][$key])] : []),
                ];
            }
        }

        return ['outcomes' => $outcomes, 'retry_at' => $retryAt];
    }

    /** Returns any completed record outcomes and the time a rate-limited batch can resume. */
    private function readRecords(array $canon, array $keys, ?string $review = null): array
    {
        if ($keys === []) {
            return ['outcomes' => [], 'retry_at' => null];
        }
        $passes = (int) config('atlas.passes');
        $system = $review ? file_get_contents(resource_path('atlas/extraction/'.$review.'.md')) : $this->prompt();
        $schema = $this->schema($review);
        if (! in_array($review, [self::COAST, self::RECONCILIATION], true)) {
            $system .= "\n\nINDEX (every entry in this world)\n".json_encode(['world' => $canon['world'], 'index' => $canon['index']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $names = [];
        foreach ($keys as $key) {
            for ($pass = 1; $pass <= $passes; $pass++) {
                $names["{$key}#{$pass}"] = $key;
            }
        }
        $responses = $this->send($names, $canon, $system, $schema);
        $retryAt = $this->rateLimitRetryAt($responses);
        if ($retryAt === null) {
            $refused = array_filter($names, fn (string $key, string $name): bool => $this->isRetryable($responses[$name] ?? null), ARRAY_FILTER_USE_BOTH);
            $cutOff = array_filter($names, fn (string $key, string $name): bool => $this->isCutOff($responses[$name] ?? null), ARRAY_FILTER_USE_BOTH);
            if ($refused !== []) {
                sleep(3);
                $responses = [...$responses, ...$this->send($refused, $canon, $system, $schema)];
                $retryAt = $this->rateLimitRetryAt($responses);
            }
            if ($cutOff !== [] && $retryAt === null) {
                $responses = [...$responses, ...$this->send($cutOff, $canon, $system, $schema, self::LONG_REPLY_TOKENS)];
                $retryAt = $this->rateLimitRetryAt($responses);
            }
        }

        $outcomes = [];
        foreach ($keys as $key) {
            $valid = [];
            $errors = [];
            $cost = 0.0;
            for ($pass = 1; $pass <= $passes; $pass++) {
                $response = $responses["{$key}#{$pass}"] ?? null;
                [$extraction, $error, $passCost] = $this->validated($response, $canon, $key, $schema, $review);
                $cost += $passCost;
                $extraction !== null ? $valid[] = $extraction : $errors[] = $error;
            }
            if (count($valid) >= (int) config('atlas.agreement')) {
                $outcomes[$key] = ['extraction' => $this->agreed($valid), 'error' => null, 'cost' => $cost];
            } elseif ($retryAt === null) {
                $outcomes[$key] = ['extraction' => null, 'error' => implode('; ', array_unique($errors)) ?: 'Too few readings agreed.', 'cost' => $cost];
            }
        }

        return ['outcomes' => $outcomes, 'retry_at' => $retryAt];
    }

    /** @param  array<string, string>  $names  pass name => record key */
    private function send(array $names, array $canon, string $system, array $schema, int $maxTokens = self::REPLY_TOKENS): array
    {
        if ($names === []) {
            return [];
        }

        return Http::pool(fn (Pool $pool): array => collect($names)->map(
            fn (string $key, string $name) => $pool->as($name)->withToken(config('atlas.openrouter_key'))->connectTimeout(10)->timeout(config('atlas.timeout'))
                ->post(self::ENDPOINT, $this->body($system, $canon['records'][$key], $schema, $maxTokens))
        )->values()->all(), concurrency: 3);
    }

    private function rateLimitRetryAt(array $responses): ?Carbon
    {
        $delay = 0;
        $now = now();
        foreach ($responses as $response) {
            if (! $response instanceof Response || $response->status() !== 429) {
                continue;
            }

            $header = trim((string) $response->header('Retry-After'));
            $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new \DateTimeZone('GMT'));
            $seconds = match (true) {
                ctype_digit($header) => (int) $header,
                $date !== false => $date->getTimestamp() - $now->getTimestamp(),
                default => (int) config('atlas.rate_limit_wait'),
            };
            $delay = max($delay, $seconds, 1);
        }

        return $delay > 0 ? $now->addSeconds($delay) : null;
    }

    private function isRetryable(mixed $response): bool
    {
        return ! $response instanceof Response || $response->serverError();
    }

    private function isCutOff(mixed $response): bool
    {
        return $response instanceof Response && $response->successful() && $response->json('choices.0.finish_reason') === 'length';
    }

    // The pinned reader can exhaust the entire response budget before emitting JSON.
    // Other providers may reject this optional parameter under strict routing.
    private function reasoningOptions(): array
    {
        return config('atlas.model') === 'deepseek/deepseek-v4.1-flash-1017' ? ['reasoning' => ['enabled' => false]] : [];
    }

    private function body(string $system, array $record, array $schema, int $maxTokens = self::REPLY_TOKENS): array
    {
        return [
            'model' => config('atlas.model'),
            ...$this->reasoningOptions(),
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => json_encode(['record' => $record], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'atlas_extraction', 'strict' => true, 'schema' => $schema]],
            // No fallback to another model or provider, and only endpoints that keep and train on nothing.
            'provider' => ['only' => [config('atlas.provider')], 'allow_fallbacks' => false, 'require_parameters' => true, 'data_collection' => 'deny', 'zdr' => true],
            'temperature' => 0,
            'seed' => config('atlas.seed'),
            'max_tokens' => $maxTokens,
            'usage' => ['include' => true],
        ];
    }

    /** One pass as [extraction, error, cost]: the reply checked the way the world requires. */
    private function validated(mixed $response, array $canon, string $key, array $schema, ?string $review): array
    {
        if (! $response instanceof Response) {
            return [null, $response instanceof Throwable ? 'The model service could not be reached.' : 'No reply.', 0.0];
        }
        $cost = (float) ($response->json('usage.cost') ?? 0);
        if ($response->failed()) {
            return [null, "The model service answered {$response->status()}.", $cost];
        }
        if ($response->json('choices.0.finish_reason') === 'length') {
            return [null, 'The reply was cut off.', $cost];
        }
        if ($response->json('error') || $response->json('choices.0.error') || ! filled($response->json('choices.0.message.content'))) {
            return [null, 'The provider returned no completed geographical reading.', $cost];
        }
        $reply = json_decode((string) $response->json('choices.0.message.content'), true);
        if (! $this->matchesSchema($reply, $schema)) {
            return [null, 'The reply did not match the extraction contract.', $cost];
        }

        if ($review === self::RECONCILIATION && ($reply['subject'] !== $canon['records'][$key]['focus']['id']
            || $reply['subject_name'] !== $canon['records'][$key]['focus']['name'])) {
            return [null, 'The reply identified a different place.', $cost];
        }
        $reading = match ($review) {
            self::RECONCILIATION => $this->checkedReconciliation($reply, $canon['records'][$key]),
            self::COAST => $this->checkedCoast($reply, $canon['records'][$key]),
            self::COVERAGE => $this->checkedCoverage($reply, $canon, $key),
            self::RELIEF, null => $this->checked($reply, $canon, $key),
        };

        return [$reading, null, $cost];
    }

    /** Check the strict contract locally too. A malformed pass must stay retryable. */
    private function matchesSchema(mixed $value, array $schema): bool
    {
        $type = match (gettype($value)) {
            'array' => array_is_list($value) ? 'array' : 'object',
            'NULL' => 'null',
            'double' => 'number',
            default => gettype($value),
        };
        $types = (array) $schema['type'];
        if (! in_array($type, $types, true) && ! ($type === 'integer' && in_array('number', $types, true))) {
            return false;
        }
        if ($type === 'object' && count($value) !== count($schema['properties'])) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $field = $schema['items'] ?? $schema['properties'][$key] ?? null;
                if (! $field || ! $this->matchesSchema($child, $field)) {
                    return false;
                }
            }

            return true;
        }

        return match ($type) {
            'string' => ! isset($schema['enum']) || in_array($value, $schema['enum'], true),
            'number' => is_finite($value),
            default => true,
        };
    }

    /** A source can support only claims from the evidence included in this request. */
    private function checkedReconciliation(array $reply, array $bundle): array
    {
        $pass = ['places' => [], 'facts' => [], 'issues' => []];
        $subject = $bundle['focus']['id'];
        $known = array_column($bundle['index'], 'name', 'id');
        $verified = fn (array $sources): bool => $sources && array_all($sources, fn (array $source) => isset($bundle['evidence'][$source['record']])
            && mb_strlen(trim($source['quote'])) >= 3 && str_contains($bundle['evidence'][$source['record']]['text'], $source['quote']));

        foreach ([...$reply['geography'], ...$reply['counts'], ...$reply['relations']] as $claim) {
            if (! $verified($claim['sources'])) {
                continue;
            }
            $type = $claim['type'] ?? 'geography';
            $object = $claim['object'] ?? null;
            $second = $claim['second_object'] ?? null;
            $value = $claim['value'] ?? null;
            $number = $claim['number'] ?? null;
            $valid = match ($type) {
                'geography' => true,
                'island_count', 'chain_count', 'position_count' => $number > 0,
                'opening_direction', 'chain_direction' => $object === null && $second === null && $value !== null,
                'direction_from', 'position' => isset($known[$object]) && $second === null && $value !== null && $subject !== $object,
                'between' => isset($known[$object], $known[$second]) && count(array_unique([$subject, $object, $second])) === 3,
            };
            if (! $valid) {
                continue;
            }

            $normal = $this->normalFact([
                'type' => $type, 'subject' => $subject, 'object' => $object, 'second_object' => $second,
                'value' => $value, 'number' => $number, 'space' => null, 'layer' => null,
                'state' => 'current', 'confidence' => 'certain',
            ]);
            $id = json_encode($normal, JSON_THROW_ON_ERROR);
            $fact = [...$normal, ...$claim['sources'][0], 'sources' => $claim['sources']];
            if (! self::supportsReconciliation($fact, $known)) {
                $pass['issues'][$id] = [
                    'type' => 'unsupported_evidence', 'entries' => [$subject], 'mention' => null,
                    'detail' => 'The cited passage does not establish '.$type.' '.($value ?? $number).' for this place.',
                    'sources' => $claim['sources'],
                ];

                continue;
            }
            $pass['facts'][$id] = $fact;
        }
        foreach ($reply['issues'] as $issue) {
            if ($verified($issue['sources'])) {
                $records = array_unique(array_column($issue['sources'], 'record'));
                sort($records);
                $pass['issues'][$issue['type'].'|'.implode(',', $records)] = [...$issue, 'entries' => [$subject], 'mention' => null];
            }
        }

        return $pass;
    }

    /** Apply the same evidence requirements to retained readings and newly reported claims. */
    public static function supportsReconciliation(array $fact, iterable $names = []): bool
    {
        $text = implode(' ', array_column($fact['sources'] ?? [], 'quote'));
        if (trim($text) === '') {
            return false;
        }
        if ($fact['type'] === 'direction_from' && isset($names[$fact['object']])) {
            return self::supportsBearing($fact, $names[$fact['object']]);
        }
        $pattern = match ($fact['type']) {
            'island_count' => '/\b(?:islands?|isles?|islets?)\b/iu',
            'chain_count' => '/\b(?:chains?|rows?|strings?)\b/iu',
            'position_count' => '/\b(?:positions?|locations?|sites?|places?)\b/iu',
            'chain_direction' => '/\b(?:chains?|rows?|strings?)\b/iu',
            'opening_direction' => '/\b(?:opens?|openings?|approach|gap|entrance|mouth)\b/iu',
            'geography' => match ($fact['value']) {
                'parallel_chains' => '/\b(?:chains?|rows?|strings?)\b.{0,120}\b(?:parallel|alongside|abreast|side.by.side|beside (?:each other|one another))\b|\bparallel\b.{0,40}\b(?:chains?|rows?)\b/isu',
                'narrow_islands' => '/\b(?:slender|thin|narrow|slim)\b(?:[\\s-]+[\\pL]+){0,2}[\\s-]+(?:islands?|isles?|islets?)\b/iu',
                'broken_arc' => '/\b(?:arc|crescent|ring|semicircle|horseshoe)\b/iu',
                'fixed_relative' => '/\b(?:fixed|frozen|froze|stable|stability|stabili[sz]ed|locked)\b.{0,100}\b(?:relative|in relation|with respect|reference frame)\b/isu',
                'unstable' => '/\b(?:unstable|instability|unpredictable|irregular)\b/iu',
                'branching_channels' => '/\b(?:branch|divide|split|fork|fan)\w*\b.{0,80}\b(?:rivers?|channels?|streams?)\b|\b(?:rivers?|channels?|streams?)\b.{0,80}\b(?:branch|divide|split|fork|fan)\w*\b/isu',
                'navigable_passage' => '/\b(?:passage|waterway|strait|channel|shipping lane)\b/iu',
                'central_island' => '/\b(?:central|dominates|surrounded|around|centre|center)\b/iu',
                default => null,
            },
            default => null,
        };

        return $pattern === null || preg_match($pattern, $text) === 1;
    }

    /** A reference across a clause boundary cannot borrow a nearby place's bearing. */
    private static function supportsBearing(array $fact, string $reference): bool
    {
        $name = preg_quote(preg_replace('/^the /iu', '', $reference), '/');
        $named = '/(?<![\pL\pN])'.$name.'(?![\pL\pN])/iu';
        $directions = implode('|', self::DIRECTIONS);
        $split = '/[,;.!?\n]|\band\s+(?=(?:'.$directions.')\s+of\b)/iu';
        $bearing = '/\b'.preg_quote($fact['value'], '/').'(?:ern)?\b/iu';
        $mentioned = false;
        foreach ($fact['sources'] as $source) {
            foreach (preg_split($split, $source['quote']) as $clause) {
                if (! preg_match($named, $clause)) {
                    continue;
                }
                $mentioned = true;
                if (preg_match($bearing, $clause)) {
                    return true;
                }
            }
        }

        // A short regional name or alias may differ from its catalogue title.
        return ! $mentioned;
    }

    private function checkedCoast(array $reply, array $record): array
    {
        $pass = ['places' => [], 'facts' => [], 'issues' => []];
        if ($reply['record'] !== $record['key'] || "entry:{$reply['subject']}" !== $record['key']
            || $reply['subject_name'] !== $record['name']) {
            return $pass;
        }

        $evidence = array_diff_key($reply, array_flip(['subject', 'subject_name', 'record', 'inlet_count']));
        foreach ($evidence as $property => $quote) {
            if ($quote === null || mb_strlen(trim($quote)) < 3 || ! str_contains($record['text'], $quote)) {
                continue;
            }
            $count = $property === 'count_quote';
            if ($count && ! ($reply['inlet_count'] > 0)) {
                continue;
            }
            $normal = $this->normalFact([
                'type' => $count ? 'inlet_count' : 'geography', 'subject' => $reply['subject'],
                'value' => $count ? null : $property, 'number' => $count ? $reply['inlet_count'] : null,
                'object' => null, 'second_object' => null, 'space' => null, 'layer' => null,
                'state' => 'current', 'confidence' => 'certain',
            ]);
            $pass['facts'][json_encode($normal, JSON_THROW_ON_ERROR)] = [...$normal, 'quote' => $quote];
        }

        return $pass;
    }

    /** Keeps what refers to real entries by their real names, quotes the record word for word, and has the fields its type needs. */
    private function checked(array $reply, array $canon, string $key): array
    {
        $names = collect($canon['index'])->pluck('name', 'id');
        $text = $this->normalised($this->recordText($canon['records'][$key]));
        $quoted = fn (?array $source): bool => ($source['record'] ?? null) === $key
            && mb_strlen($this->normalised($source['quote'] ?? '')) >= 3 && str_contains($text, $this->normalised($source['quote'] ?? ''));
        $named = fn (?int $id, ?string $name): bool => $id === null
            ? $name === null
            : $names->has($id) && $this->normalised($name ?? '') === $this->normalised($names[$id]);

        $places = [];
        foreach ($reply['places'] as $place) {
            if ("entry:{$place['entry']}" === $key && $named($place['entry'], $place['name']) && $quoted($place['source'])) {
                $places[$place['entry']] = [
                    'entry' => $place['entry'], 'kind' => $place['kind'], 'settlement' => $place['settlement'],
                    'nature' => $place['nature'], 'layer' => $place['layer'],
                    'space' => $place['space'], 'state' => $place['state'], 'motion' => $place['motion'],
                    'quote' => $place['source']['quote'],
                ];
            }
        }
        $facts = [];
        $issues = [];
        foreach ($reply['facts'] as $fact) {
            if (! $named($fact['subject'], $fact['subject_name']) || ! $named($fact['object'], $fact['object_name'])
                || ! $named($fact['second_object'], $fact['second_object_name']) || ! $named($fact['space'], $fact['space_name'])
                || ! $quoted($fact['source']) || ! $this->hasItsFields($fact)) {
                continue;
            }

            $normal = $this->normalFact($fact);
            $id = json_encode($normal, JSON_THROW_ON_ERROR);
            $values = self::VALUES[$fact['type']] ?? null;
            if ($values !== null && ! in_array($fact['value'], $values, true)) {
                $issues[$id] = [
                    'type' => 'unmapped_value', 'entries' => [$fact['subject']], 'mention' => null,
                    'detail' => 'Unsupported '.$fact['type'].' value: '.$fact['value'], 'sources' => [$fact['source']],
                ];

                continue;
            }
            $facts[$id] = [...$normal, 'quote' => $fact['source']['quote']];
        }
        foreach ($reply['issues'] as $issue) {
            if (! $issue['sources'] || ! array_all($issue['sources'], $quoted)) {
                continue;
            }
            $entries = array_values(array_unique(array_filter($issue['entries'], fn ($id): bool => $names->has($id))));
            sort($entries);
            $mention = $issue['type'] === 'place_without_entry' ? $this->mention($issue['mention'] ?? '') : '';
            if ($issue['type'] === 'place_without_entry' && ($mention === '' || ! str_contains($text, $mention))) {
                continue;
            }
            $issues[$issue['type'].'|'.implode(',', $entries).'|'.$mention] = [
                'type' => $issue['type'], 'entries' => $entries, 'mention' => $issue['mention'],
                'detail' => $issue['detail'], 'sources' => $issue['sources'],
            ];
        }

        return ['places' => $places, 'facts' => $facts, 'issues' => $issues];
    }

    private function hasItsFields(array $fact): bool
    {
        $number = $fact['number'];
        if (in_array($fact['type'], ['island_count', 'continent_count'], true)
            && ($number === null || $number < 0 || $number > PHP_INT_MAX || floor($number) !== (float) $number)) {
            return false;
        }
        if (in_array($fact['type'], ['min_land_percent', 'max_land_percent'], true) && ! ($fact['number'] > 0 && $fact['number'] <= 100)) {
            return false;
        }
        if (in_array($fact['type'], ['between', 'shared_between'], true) && $fact['object'] === $fact['second_object']) {
            return false;
        }
        foreach (self::FACT_FIELDS as $field => $types) {
            $needed = in_array($fact['type'], $types, true) && ! ($field === 'object' && $fact['type'] === 'direction_in');
            $optional = ($field === 'object' && $fact['type'] === 'direction_in') || ($field === 'second_object' && $fact['type'] === 'connection');
            if (! $optional && ($fact[$field] !== null) !== $needed) {
                return false;
            }
        }

        $value = $fact['value'];
        if (in_array($fact['type'], self::DESCRIPTIONS, true)) {
            return filled($value) && str_contains($this->normalised($fact['source']['quote']), $this->normalised($value));
        }

        return ($value !== null) === isset(self::VALUES[$fact['type']]);
    }

    /** Symmetric relations and unordered pairs are stored one way, so agreeing passes compare equal. */
    private function normalFact(array $fact): array
    {
        [$subject, $object, $second] = [$fact['subject'], $fact['object'], $fact['second_object']];
        if (in_array($fact['type'], self::SYMMETRIC, true) && $object !== null && $object < $subject) {
            [$subject, $object] = [$object, $subject];
        }
        if (in_array($fact['type'], ['between', 'shared_between'], true) && $object !== null && $second !== null && $second < $object) {
            [$object, $second] = [$second, $object];
        }
        $number = $fact['number'];
        if (is_float($number) && floor($number) === $number) {
            $number = (int) $number;
        }

        return [
            'type' => $fact['type'], 'subject' => $subject, 'object' => $object, 'second_object' => $second,
            'value' => $fact['value'], 'number' => $number, 'space' => $fact['space'], 'layer' => $fact['layer'],
            'state' => $fact['state'], 'confidence' => $fact['confidence'],
        ];
    }

    /** Vote separately on independent roles. Uncertain state or layer cannot authorize placement. */
    private function agreed(array $passes): array
    {
        $need = (int) config('atlas.agreement');
        $agreed = ['places' => [], 'facts' => [], 'issues' => []];
        foreach (['facts', 'issues'] as $part) {
            $counts = [];
            foreach ($passes as $pass) {
                foreach ($pass[$part] as $id => $item) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                    if (isset($item['sources'], $agreed[$part][$id]['sources'])) {
                        $sources = [...$agreed[$part][$id]['sources'], ...$item['sources']];
                        $agreed[$part][$id]['sources'] = array_values(array_unique($sources, SORT_REGULAR));

                        continue;
                    }
                    $agreed[$part][$id] ??= $item;
                }
            }
            $agreed[$part] = array_values(array_filter($agreed[$part], fn ($item, $id): bool => $counts[$id] >= $need, ARRAY_FILTER_USE_BOTH));
        }
        $candidates = collect($passes)->flatMap(fn ($pass) => array_values($pass['places']))->groupBy('entry');
        foreach ($candidates as $id => $places) {
            $entry = $places->first();
            $disputed = [];
            foreach (['kind', 'nature', 'settlement', 'space', 'layer', 'motion', 'state'] as $attribute) {
                $votes = $places->groupBy(fn ($place) => json_encode($place[$attribute], JSON_THROW_ON_ERROR));
                $majority = $votes->first(fn ($group) => $group->count() >= $need);
                if ($majority) {
                    $entry[$attribute] = $majority->first()[$attribute];

                    continue;
                }
                $disputed[] = $attribute;
                $entry[$attribute] = null;
            }
            if ($disputed) {
                $agreed['issues'][] = ['type' => 'extraction_disagreement', 'entries' => [$id], 'mention' => null,
                    'detail' => 'Readings did not agree on '.implode(', ', $disputed).'.',
                    'sources' => $places->pluck('quote')->unique()->map(fn ($quote) => ['record' => 'entry:'.$id, 'quote' => $quote])->values()->all()];
            }
            if ($places->count() < $need) {
                continue;
            }
            if ($entry['kind'] === null) {
                $entry['kind'] = $entry['space'] === true ? 'space' : 'unclassified';
            }
            if (in_array('layer', $disputed, true) || $entry['state'] === null || $entry['kind'] === 'unclassified' || $entry['space'] === null) {
                $entry['state'] = 'uncertain';
            }
            $entry['quotes'] = $places->pluck('quote')->unique()->values()->all();
            $agreed['places'][] = $entry;
        }
        if (! $agreed['facts'] && collect($passes)->contains(fn ($pass) => ! empty($pass['facts']))) {
            $claims = collect($passes)->flatMap(fn ($pass) => array_values($pass['facts']));
            $agreed['issues'][] = ['type' => 'extraction_disagreement', 'entries' => $claims->pluck('subject')->unique()->values()->all(), 'mention' => null,
                'detail' => 'No spatial claims reached agreement. Review the source before relying on this reading.',
                'quotes' => $claims->pluck('quote')->unique()->values()->all()];
        }

        return $agreed;
    }

    private function store(World $world, ?WorldGeographyRecord $record, string $key, array $source, array $outcome): void
    {
        $record ??= $world->geographyRecords()->make(['record_key' => $key]);
        $fingerprint = $this->fingerprint($source);
        // A failed read retains the previous history pointer. Only a successful pass can replace it.
        $record->fill($outcome['error'] === null
            ? ['fingerprint' => $fingerprint, 'status' => WorldGeographyRecord::READ, 'extraction' => $outcome['extraction'], 'error' => null, 'read_at' => now()]
            : ['fingerprint' => $record->fingerprint ?? $fingerprint, 'status' => WorldGeographyRecord::FAILED, 'error' => $outcome['error']]);
        $record->fill([
            'contract' => $outcome['error'] && $record->extraction ? $record->contract : config('atlas.contract'), 'model' => config('atlas.model'), 'passes' => (int) config('atlas.passes'),
            'cost' => (float) $record->cost + $outcome['cost'],
        ])->saveReading($outcome['cost']);
        if ($outcome['error'] !== null) {
            Log::warning('Atlas geography reading failed.', ['world_id' => $world->id, 'record' => $key, 'error' => $outcome['error']]);
        }
    }

    private function recordText(array $record): string
    {
        return isset($record['from'])
            ? implode(' ', [$record['from_name'], $record['label'], $record['to_name'], $record['text']])
            : implode(' ', [$record['name'], $record['text']]);
    }

    private function namesIndex(array $index): array
    {
        $names = [];
        foreach ($index as $entry) {
            foreach ([$entry['name'], ...$entry['aliases']] as $name) {
                $names[$this->mention($name)] = $entry['id'];
            }
        }

        return $names;
    }

    private function mention(string $text): string
    {
        return preg_replace('/^the /', '', $this->normalised($text));
    }

    private function normalised(string $text): string
    {
        $text = str_replace(['’', '‘', '“', '”', '–', '—'], ["'", "'", '"', '"', '-', '-'], $text);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }

    private function text(?string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
    }

    private function prompt(): string
    {
        return file_get_contents(resource_path('atlas/extraction/prompt-'.config('atlas.contract').'.md'));
    }

    private function schema(?string $review = null): array
    {
        $contract = match ($review) {
            self::RELIEF, null => config('atlas.contract'),
            self::COAST, self::RECONCILIATION, self::COVERAGE => $review,
        };

        return json_decode(file_get_contents(resource_path('atlas/extraction/schema-'.$contract.'.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
