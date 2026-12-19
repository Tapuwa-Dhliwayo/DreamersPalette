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
    private const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

    private const FACT_FIELDS = [
        'object' => ['coastal_water', 'embedded_in', 'detached_from', 'min_land_percent', 'max_land_percent', 'inside', 'direction_from', 'distance_from', 'adjacent_to', 'larger_than', 'offshore_of', 'above', 'below', 'connection', 'orbits', 'between'],
        'second_object' => ['between'],
        'value' => ['geography', 'direction_in', 'direction_from', 'distance_from', 'size', 'terrain', 'climate', 'elevation', 'connection'],
        'number' => ['min_land_percent', 'max_land_percent', 'orbital_order', 'orbital_period_days'],
    ];

    private const SYMMETRIC = ['adjacent_to', 'connection'];

    private const REPLY_TOKENS = 16000;

    private const LONG_REPLY_TOKENS = 48000;

    private const MAP_SOURCE_FORMAT = 13;

    public function isConfigured(): bool
    {
        return filled(config('atlas.openrouter_key'));
    }

    public function batchLeaseSeconds(): int
    {
        // The first request and both retry pools can each consume the full timeout.
        return (int) config('atlas.timeout') * 3 + 60;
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

        return [
            'total' => count($canon['records']),
            'read' => $stored->filter(fn (WorldGeographyRecord $record): bool => $record->isRead() && ! in_array($record->record_key, $pending, true))->count(),
            'pending' => count($pending),
            'pending_keys' => $pending,
            'failed' => $stored->where('status', WorldGeographyRecord::FAILED)->count(),
            'last_read_at' => $stored->max('read_at'),
            'cost' => round($stored->sum('cost'), 4),
        ];
    }

    /** The accepted readings of records that still exist; an archived entry's reading no longer counts. */
    public function currentReadings(World $world): Collection
    {
        $names = $world->entries()->reorder()->pluck('name', 'id');
        $keys = [
            ...$names->keys()->map(fn (int $id): string => "entry:{$id}"),
            ...$world->relationships()->reorder()->pluck('id')->map(fn (int $id): string => "relationship:{$id}"),
        ];

        $readings = $world->geographyRecords()->whereNotNull('extraction')->whereIn('record_key', $keys)->orderBy('record_key')->get();
        $water = $readings->filter(fn (WorldGeographyRecord $reading): bool => $reading->contract !== 'v6' && in_array($reading->extraction['places'][0]['kind'] ?? null, ['ocean', 'sea'], true)
        );
        $notes = $world->entries()->whereIn('id', $water->map(fn ($reading) => $reading->extraction['places'][0]['entry']))
            ->pluck('notes_md', 'id');
        $entryIds = $names->groupBy(fn (string $name): string => mb_strtolower($name), preserveKeys: true)
            ->filter(fn ($matches): bool => $matches->count() === 1)
            ->map(fn ($matches): int => $matches->keys()->first())->all();
        foreach ($water as $reading) {
            $id = $reading->extraction['places'][0]['entry'];
            $fact = $this->explicitWaterLocation($id, $names[$id], $world->name, ltrim($notes[$id] ?? ''), $entryIds);
            if ($fact !== null) {
                $reading->extraction = [...$reading->extraction, 'facts' => [...$reading->extraction['facts'], $fact]];
            }
        }

        return $readings;
    }

    /** Use a direct statement or a named coastline in the author's current water entry. */
    private function explicitWaterLocation(int $id, string $name, string $world, string $notes, array $entryIds): ?array
    {
        $direction = '(north(?:east|west)?|south(?:east|west)?|east|west)';
        $subject = '(?:the\s+)?'.preg_quote($name, '/');
        $setting = preg_quote($world, '/');
        $fact = ['subject' => $id, 'object' => null, 'second_object' => null, 'value' => null, 'number' => null];
        if (preg_match('/^'.$subject.'\s+(?:lies|is)\s+'.$direction.'\s+of\s+'.$setting.'[’\']s\s+(?:principal\s+)?continents\b/iu', $notes, $match)) {
            return [...$fact, 'type' => 'direction_in', 'value' => strtolower($match[1]), 'quote' => $match[0]];
        }
        if (preg_match('/^([^\r\n]+?)[’\']s\s+(?:[\p{L}-]+\s+){0,3}(?:environment|coast|shore|waters)\b/iu', $notes, $match)) {
            $host = $entryIds[mb_strtolower($match[1])] ?? null;
            if ($host !== null && $host !== $id) {
                return [...$fact, 'type' => 'coastal_water', 'object' => $host, 'quote' => $match[0]];
            }
        }

        return null;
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
    public function readNext(World $world, int $limit, array $skip = []): array
    {
        $lock = Cache::lock("atlas-geography-read:{$world->id}", $this->batchLeaseSeconds());
        if (! $lock->get()) {
            return ['attempted' => [], 'failed' => [], 'busy' => true, 'retry_at' => null];
        }

        try {
            $canon = $this->records($world);
            $stored = $world->geographyRecords()->get()->keyBy('record_key');
            $this->forgetRemoved($world, $canon, $stored);
            $keys = array_slice(array_values(array_diff($this->pendingKeys($canon, $stored), $skip)), 0, $limit);
            $failed = [];
            ['outcomes' => $outcomes, 'retry_at' => $retryAt] = $this->readRecords($canon, $keys);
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
            if (! $record || ! $record->isRead() || $record->fingerprint !== $this->fingerprint($canon['records'][$key])) {
                return true;
            }

            // A place the record named had no entry when it was read; it has one now, so read it again.
            return collect($record->extraction['issues'] ?? [])->contains(
                fn (array $issue): bool => $issue['type'] === 'place_without_entry' && isset($names[$this->mention($issue['mention'] ?? '')])
            );
        }));
    }

    /** A deleted entry or relationship takes its reading with it, so its places leave the map. */
    private function forgetRemoved(World $world, array $canon, $stored): void
    {
        $gone = $stored->keys()->diff(array_keys($canon['records']));
        if ($gone->isNotEmpty()) {
            $world->geographyRecords()->whereIn('record_key', $gone)->delete();
        }
    }

    private function fingerprint(array $record, ?string $contract = null): string
    {
        return hash('sha256', implode('|', [$contract ?? config('atlas.contract'), config('atlas.model'), config('atlas.provider'), json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]));
    }

    /** Returns any completed record outcomes and the time a rate-limited batch can resume. */
    private function readRecords(array $canon, array $keys): array
    {
        if ($keys === []) {
            return ['outcomes' => [], 'retry_at' => null];
        }
        $passes = (int) config('atlas.passes');
        $system = $this->prompt()."\n\nINDEX (every entry in this world)\n".json_encode(['world' => $canon['world'], 'index' => $canon['index']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $names = [];
        foreach ($keys as $key) {
            for ($pass = 1; $pass <= $passes; $pass++) {
                $names["{$key}#{$pass}"] = $key;
            }
        }
        $responses = $this->send($names, $canon, $system);
        $retryAt = $this->rateLimitRetryAt($responses);
        if ($retryAt === null) {
            $refused = array_filter($names, fn (string $key, string $name): bool => $this->isRetryable($responses[$name] ?? null), ARRAY_FILTER_USE_BOTH);
            $cutOff = array_filter($names, fn (string $key, string $name): bool => $this->isCutOff($responses[$name] ?? null), ARRAY_FILTER_USE_BOTH);
            if ($refused !== []) {
                sleep(3);
                $responses = [...$responses, ...$this->send($refused, $canon, $system)];
                $retryAt = $this->rateLimitRetryAt($responses);
            }
            if ($cutOff !== [] && $retryAt === null) {
                $responses = [...$responses, ...$this->send($cutOff, $canon, $system, self::LONG_REPLY_TOKENS)];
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
                [$extraction, $error, $passCost] = $this->validated($response, $canon, $key);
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
    private function send(array $names, array $canon, string $system, int $maxTokens = self::REPLY_TOKENS): array
    {
        if ($names === []) {
            return [];
        }

        return Http::pool(fn (Pool $pool): array => collect($names)->map(
            fn (string $key, string $name) => $pool->as($name)->withToken(config('atlas.openrouter_key'))->connectTimeout(10)->timeout(config('atlas.timeout'))
                ->post(self::ENDPOINT, $this->body($system, $canon['records'][$key], $maxTokens))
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

    private function body(string $system, array $record, int $maxTokens = self::REPLY_TOKENS): array
    {
        return [
            'model' => config('atlas.model'),
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => json_encode(['record' => $record], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'atlas_extraction', 'strict' => true, 'schema' => $this->schema()]],
            // No fallback to another model or provider, and only endpoints that keep and train on nothing.
            'provider' => ['only' => [config('atlas.provider')], 'allow_fallbacks' => false, 'require_parameters' => true, 'data_collection' => 'deny', 'zdr' => true],
            'temperature' => 0,
            'seed' => config('atlas.seed'),
            'max_tokens' => $maxTokens,
            'usage' => ['include' => true],
        ];
    }

    /** One pass as [extraction, error, cost]: the reply checked the way the world requires. */
    private function validated(mixed $response, array $canon, string $key): array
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
        $reply = json_decode((string) $response->json('choices.0.message.content'), true);
        if (! is_array($reply) || ! isset($reply['places'], $reply['facts'], $reply['issues'])) {
            return [null, 'The reply did not match the extraction contract.', $cost];
        }

        return [$this->checked($reply, $canon, $key), null, $cost];
    }

    /** Keeps what refers to real entries by their real names, quotes the record word for word, and has the fields its type needs. */
    private function checked(array $reply, array $canon, string $key): array
    {
        $names = collect($canon['index'])->pluck('name', 'id');
        $text = $this->normalised($this->recordText($canon['records'][$key]));
        $quoted = fn (?array $source): bool => ($source['record'] ?? null) === $key
            && mb_strlen($this->normalised($source['quote'] ?? '')) >= 3 && str_contains($text, $this->normalised($source['quote'] ?? ''));
        $named = fn (?int $id, ?string $name): bool => $id === null || ($names->has($id) && $this->normalised($name ?? '') === $this->normalised($names[$id]));

        $places = [];
        foreach ($reply['places'] as $place) {
            if ("entry:{$place['entry']}" === $key && $named($place['entry'], $place['name']) && $quoted($place['source'])) {
                $places[$place['entry']] = [
                    'entry' => $place['entry'], 'kind' => $place['kind'], 'settlement' => $place['settlement'],
                    'nature' => $place['nature'], 'layer' => $place['layer'], 'quote' => $place['source']['quote'],
                ];
            }
        }
        $facts = [];
        foreach ($reply['facts'] as $fact) {
            if ($named($fact['subject'], $fact['subject_name']) && $named($fact['object'], $fact['object_name'])
                && $named($fact['second_object'], $fact['second_object_name']) && $this->hasItsFields($fact) && $quoted($fact['source'])) {
                $normal = $this->normalFact($fact);
                $facts[$this->factKey($normal)] = [...$normal, 'quote' => $fact['source']['quote']];
            }
        }
        $issues = [];
        foreach ($reply['issues'] as $issue) {
            $entries = array_values(array_unique(array_filter($issue['entries'], fn ($id): bool => $names->has($id))));
            sort($entries);
            $mention = $issue['type'] === 'place_without_entry' ? $this->mention($issue['mention'] ?? '') : '';
            $issues[$issue['type'].'|'.implode(',', $entries).'|'.$mention] = ['type' => $issue['type'], 'entries' => $entries, 'mention' => $issue['mention'], 'detail' => $issue['detail']];
        }

        return ['places' => $places, 'facts' => $facts, 'issues' => $issues];
    }

    private function hasItsFields(array $fact): bool
    {
        if (in_array($fact['type'], ['min_land_percent', 'max_land_percent'], true) && ! ($fact['number'] > 0 && $fact['number'] <= 100)) {
            return false;
        }
        foreach (self::FACT_FIELDS as $field => $types) {
            $needed = in_array($fact['type'], $types, true) && ! ($field === 'object' && $fact['type'] === 'direction_in');
            $optional = ($field === 'object' && $fact['type'] === 'direction_in') || ($field === 'second_object' && $fact['type'] === 'connection');
            if (! $optional && ($fact[$field] !== null) !== $needed) {
                return false;
            }
        }

        return true;
    }

    /** Symmetric relations and unordered pairs are stored one way, so agreeing passes compare equal. */
    private function normalFact(array $fact): array
    {
        [$subject, $object, $second] = [$fact['subject'], $fact['object'], $fact['second_object']];
        if (in_array($fact['type'], self::SYMMETRIC, true) && $object !== null && $object < $subject) {
            [$subject, $object] = [$object, $subject];
        }
        if ($fact['type'] === 'between' && $object !== null && $second !== null && $second < $object) {
            [$object, $second] = [$second, $object];
        }
        $number = $fact['number'];
        if (is_float($number) && floor($number) === $number) {
            $number = (int) $number;
        }

        return ['type' => $fact['type'], 'subject' => $subject, 'object' => $object, 'second_object' => $second, 'value' => $fact['value'], 'number' => $number];
    }

    private function factKey(array $fact): string
    {
        return implode('|', [$fact['type'], $fact['subject'], $fact['object'], $fact['second_object'], $fact['value'], $fact['number']]);
    }

    /** What at least `agreement` passes stated; the place takes the reading most passes gave. */
    private function agreed(array $passes): array
    {
        $need = (int) config('atlas.agreement');
        $agreed = ['places' => [], 'facts' => [], 'issues' => []];
        foreach (['facts', 'issues'] as $part) {
            $counts = [];
            foreach ($passes as $pass) {
                foreach ($pass[$part] as $id => $item) {
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                    $agreed[$part][$id] ??= $item;
                }
            }
            $agreed[$part] = array_values(array_filter($agreed[$part], fn ($item, $id): bool => $counts[$id] >= $need, ARRAY_FILTER_USE_BOTH));
        }
        $readings = [];
        foreach ($passes as $pass) {
            $reading = json_encode(array_map(fn (array $place): array => array_diff_key($place, ['quote' => 1]), array_values($pass['places'])));
            $readings[$reading] = ($readings[$reading] ?? 0) + 1;
        }
        arsort($readings);
        $top = array_key_first($readings);
        if ($readings[$top] >= $need) {
            $chosen = collect($passes)->first(fn (array $pass): bool => json_encode(array_map(fn (array $place): array => array_diff_key($place, ['quote' => 1]), array_values($pass['places']))) === $top);
            $agreed['places'] = array_values($chosen['places']);
        }

        return $agreed;
    }

    private function store(World $world, ?WorldGeographyRecord $record, string $key, array $source, array $outcome): void
    {
        $record ??= $world->geographyRecords()->make(['record_key' => $key]);
        $fingerprint = $this->fingerprint($source);
        // A contract upgrade can lose agreement on a place's kind despite unchanged prose.
        // Keep the previously agreed identity only when the original input still hashes identically.
        $prior = $record->extraction['places'][0] ?? null;
        $place = $outcome['extraction']['places'][0] ?? null;
        $invalidLand = ($place['nature'] ?? null) === 'cosmological' && in_array($place['kind'], ['continent', 'supercontinent', 'island', 'archipelago'], true);
        if ($outcome['error'] === null && $prior && (! $place || $invalidLand) && $record->contract !== config('atlas.contract')
            && $record->fingerprint === $this->fingerprint($source, $record->contract)) {
            $outcome['extraction']['places'] = [$prior];
            $outcome['extraction']['identity_contract'] = $record->contract;
        }
        // A failed reading keeps the last accepted one, so a model outage never empties a map.
        $record->fill($outcome['error'] === null
            ? ['fingerprint' => $fingerprint, 'status' => WorldGeographyRecord::READ, 'extraction' => $outcome['extraction'], 'error' => null, 'read_at' => now()]
            : ['fingerprint' => $record->fingerprint ?? $fingerprint, 'status' => WorldGeographyRecord::FAILED, 'error' => $outcome['error']]);
        $record->fill([
            'contract' => $outcome['error'] && $record->extraction ? $record->contract : config('atlas.contract'), 'model' => config('atlas.model'), 'passes' => (int) config('atlas.passes'),
            'cost' => (float) $record->cost + $outcome['cost'],
        ])->save();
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

    private function schema(): array
    {
        return json_decode(file_get_contents(resource_path('atlas/extraction/schema-'.config('atlas.contract').'.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
