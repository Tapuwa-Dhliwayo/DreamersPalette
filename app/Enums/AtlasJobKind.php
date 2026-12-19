<?php

namespace App\Enums;

/** Engine work an atlas job runs. Building, applying and restoring arrive with later checkpoints. */
enum AtlasJobKind: string
{
    case Preview = 'preview';
}
