<?php

namespace App\Enums;

/** Engine work an atlas job runs. */
enum AtlasJobKind: string
{
    case Preview = 'preview';
    case Propose = 'propose';
}
