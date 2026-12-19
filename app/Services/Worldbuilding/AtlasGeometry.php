<?php

namespace App\Services\Worldbuilding;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The content-addressed store of atlas foundations: manifests, geometry blobs and previews,
 * on the private disk under atlas-geometry/. The engine runs in a Node process through
 * resources/atlas/cli/foundation.mjs and writes only into a staging directory of its own.
 * Nothing enters the store until its bytes hash to the name it will be stored under, and
 * nothing in the store is ever overwritten with different bytes.
 */
class AtlasGeometry
{
    private const ROOT = 'atlas-geometry';

    /** A proposal restores and validates two worlds; Anubis's budget for that is under a minute. */
    private const TIMEOUT_SECONDS = 180;

    /** Builds a foundation from a definition and editor state and returns its manifest hash. */
    public function build(array $definition, ?array $state): string
    {
        return $this->staged(function (string $staging) use ($definition, $state): string {
            $result = $this->run('build', $staging, ['definition' => $definition, 'state' => $state]);
            $this->keepStaged($staging, $result);

            return $result['manifest'];
        });
    }

    /** Keeps what an engine run staged: its new blobs, then its manifest. */
    private function keepStaged(string $staging, array $result): void
    {
        foreach ($result['blobs'] as $blob) {
            if ($blob['staged']) {
                $this->keep("{$staging}/{$blob['hash']}.gz", $this->blobPath($blob['hash']), $blob['hash'], compressed: true);
            }
        }
        $manifest = "{$staging}/{$result['manifest']}.json";
        if (is_file($manifest)) {
            $this->keep($manifest, $this->manifestPath($result['manifest']), $result['manifest'], compressed: false);
        }
    }

    /**
     * Applies selected additions from a draft definition to a stored foundation, then reviews
     * and checks the candidate. The candidate is kept whether or not it passes: it is what the
     * author reviews, and its blobs are shared with the base wherever nothing changed.
     *
     * @return array{manifest: string, review: array, checks: array}
     */
    public function propose(string $base, array $definition, array $additions): array
    {
        return $this->staged(function (string $staging) use ($base, $definition, $additions): array {
            $result = $this->run('propose', $staging, ['base' => $base, 'definition' => $definition, 'additions' => array_values($additions)]);
            $this->keepStaged($staging, $result);

            return ['manifest' => $result['manifest'], 'review' => $result['review'], 'checks' => $result['checks']];
        });
    }

    /** Every blob a stored foundation refers to, in a stable order. */
    public function blobsOf(string $manifest): array
    {
        $realms = json_decode($this->manifestText($manifest), true, flags: JSON_THROW_ON_ERROR)['realms'];
        $hashes = [];
        array_walk_recursive($realms, function ($value) use (&$hashes): void {
            if (is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value)) {
                $hashes[$value] = true;
            }
        });
        $hashes = array_keys($hashes);
        sort($hashes);

        return $hashes;
    }

    /** The stored gzip bytes of a blob, exactly as kept. The reader verifies the digest after decompressing. */
    public function blobFile(string $hash): string
    {
        $path = $this->disk()->path($this->blobPath($hash));
        if (! is_file($path)) {
            throw new AtlasFoundationFailed('missing_buffer', "Blob {$hash} is not in the store.");
        }

        return $path;
    }

    /** Renders one realm of a stored foundation and returns the preview's path on the private disk. */
    public function preview(string $manifest, string $realm, int $width, int $height): string
    {
        $path = self::ROOT."/previews/{$manifest}-{$realm}-{$width}x{$height}.png";
        if ($this->disk()->exists($path)) {
            return $path;
        }

        return $this->staged(function (string $staging) use ($manifest, $realm, $width, $height, $path): string {
            $result = $this->run('render', $staging, ['manifest' => $manifest, 'realm' => $realm, 'width' => $width, 'height' => $height]);
            File::ensureDirectoryExists(dirname($this->disk()->path($path)));
            File::move("{$staging}/{$result['png']}", $this->disk()->path($path));

            return $path;
        });
    }

    /** The exact canonical manifest text, verified against its hash. */
    public function manifestText(string $manifest): string
    {
        $text = $this->disk()->get($this->manifestPath($manifest));
        if ($text === null || hash('sha256', $text) !== $manifest) {
            throw new AtlasFoundationFailed('integrity_failure', "Manifest {$manifest} is missing or does not match its digest.");
        }

        return $text;
    }

    private function run(string $command, string $staging, array $request): array
    {
        $process = new Process([
            config('studio.node_binary'), '--max-old-space-size=768', resource_path('atlas/cli/foundation.mjs'),
            $command, '--store', $this->disk()->path(self::ROOT), '--staging', $staging,
        ], base_path(), timeout: self::TIMEOUT_SECONDS);
        $process->setInput(json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->run();

        $reply = json_decode(trim($process->getOutput()), true);
        if (isset($reply['error'])) {
            throw new AtlasFoundationFailed($reply['error']['code'], $reply['error']['message'], $reply['error']['features'] ?? []);
        }
        if (! $process->isSuccessful() || ! is_array($reply)) {
            throw new RuntimeException("The atlas engine could not {$command} a foundation: ".trim($process->getErrorOutput()));
        }

        return $reply;
    }

    /** Runs an operation in a staging directory of its own and always removes it afterwards. */
    private function staged(callable $operation): mixed
    {
        $staging = $this->disk()->path(self::ROOT.'/staging/'.Str::uuid());
        File::ensureDirectoryExists($staging);
        try {
            return $operation($staging);
        } finally {
            File::deleteDirectory($staging);
        }
    }

    /** Moves a staged file into the store once its bytes are proven to be the ones its name claims. */
    private function keep(string $staged, string $target, string $hash, bool $compressed): void
    {
        $bytes = file_get_contents($staged);
        $content = $compressed ? gzdecode($bytes) : $bytes;
        if ($content === false || hash('sha256', $content) !== $hash) {
            throw new AtlasFoundationFailed('integrity_failure', "Staged file {$hash} does not match its digest.");
        }
        $path = $this->disk()->path($target);
        if (is_file($path)) {
            return;
        }
        File::ensureDirectoryExists(dirname($path));
        File::move($staged, $path);
    }

    private function blobPath(string $hash): string
    {
        return self::ROOT.'/blobs/'.substr($hash, 0, 2)."/{$hash}.gz";
    }

    private function manifestPath(string $hash): string
    {
        return self::ROOT.'/manifests/'.substr($hash, 0, 2)."/{$hash}.json";
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('local');
    }
}
