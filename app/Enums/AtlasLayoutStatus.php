<?php

namespace App\Enums;

enum AtlasLayoutStatus: string
{
    case Preparing = 'preparing';
    /** Drawn and kept beside the established map. */
    case Ready = 'ready';
    /** The records describe nothing to draw, or drawing stopped. */
    case Failed = 'failed';
    case Chosen = 'chosen';
    case Discarded = 'discarded';

    /** Still shown beside the map. */
    public function isKept(): bool
    {
        return match ($this) {
            self::Preparing, self::Ready, self::Failed => true,
            self::Chosen, self::Discarded => false,
        };
    }
}
