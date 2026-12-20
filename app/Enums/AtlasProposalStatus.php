<?php

namespace App\Enums;

enum AtlasProposalStatus: string
{
    case Preparing = 'preparing';
    /** Placed and checked; waiting for the author. */
    case Ready = 'ready';
    /** Every place in the records is already on the map. */
    case Empty = 'empty';
    /** The records ask for something this kind of change cannot place, such as a moved continent. */
    case Unresolved = 'unresolved';
    case Failed = 'failed';
    case Accepted = 'accepted';
    case Dismissed = 'dismissed';
    /** A newer proposal or another change to the map replaced it before a decision. */
    case Superseded = 'superseded';

    public function isOpen(): bool
    {
        return match ($this) {
            self::Preparing, self::Ready, self::Empty, self::Unresolved, self::Failed => true,
            self::Accepted, self::Dismissed, self::Superseded => false,
        };
    }
}
