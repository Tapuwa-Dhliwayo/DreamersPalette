<?php

namespace App\Enums;

/** Engine work an atlas job runs. */
enum AtlasJobKind: string
{
    case Preview = 'preview';
    case Propose = 'propose';
    /** Freezes a revision drawn before foundations existed, so new records grow around it. */
    case Establish = 'establish';
    case Layout = 'layout';
}
