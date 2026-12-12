<?php

namespace App\Services\Exchange;

use RuntimeException;

/** The map moved on since the client read it, so the image it asked for is no longer the one saved. */
class MapRevisionChanged extends RuntimeException
{
    public function __construct(public readonly int $current)
    {
        parent::__construct('This map changed. Fetch it again before copying its image.');
    }
}
