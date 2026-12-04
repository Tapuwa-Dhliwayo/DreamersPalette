<?php

// Atlas extraction reads world records with one pinned model. The 2026/12/04 benchmark chose it for
// consistency across identical requests; changing model, provider or contract re-reads every record.
return [
    'openrouter_key' => env('OPENROUTER_API_KEY'),
    'model' => env('ATLAS_EXTRACTION_MODEL', 'deepseek/deepseek-v4.1-flash-1017'),
    'provider' => env('ATLAS_EXTRACTION_PROVIDER', 'sail-research'),
    'seed' => 20261204,
    'contract' => 'v5',
    // Each record is read this many times; a fact is kept only when `agreement` passes state it.
    'passes' => 3,
    'agreement' => 2,
    // Records read per step of the Atlas page's progress loop.
    'batch' => 6,
    'timeout' => 240,
];
