<?php

namespace App\Services\Worldbuilding;

use RuntimeException;

/**
 * The engine or its adapter refused a foundation operation. The code is one of the contract's
 * failure codes (docs/atlas/FOUNDATION_CONTRACT.md) or `invalid_request` / `adapter_failure`.
 */
class AtlasFoundationFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
