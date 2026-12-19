<?php

namespace App\Services\Worldbuilding;

use RuntimeException;

/**
 * The engine or its adapter refused a foundation operation. The code is one of the contract's
 * failure codes (docs/atlas/FOUNDATION_CONTRACT.md) or `invalid_request` / `adapter_failure`.
 */
class AtlasFoundationFailed extends RuntimeException
{
    /** `$features` are the feature keys the engine named, when it named any. */
    public function __construct(public readonly string $reason, string $message, public readonly array $features = [])
    {
        parent::__construct($message);
    }
}
