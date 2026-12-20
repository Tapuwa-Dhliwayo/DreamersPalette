<?php

namespace App\Enums;

/** What created a map revision. Revisions saved before this existed have none. */
enum MapVersionKind: string
{
    case Build = 'build';
    case Edit = 'edit';
    case Archive = 'archive';
    case Restore = 'restore';
    case Addition = 'addition';
    case Establish = 'establish';
    case Layout = 'layout';
}
