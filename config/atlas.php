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
    // Read one record's three passes at a time.
    'batch' => 1,
    'rate_limit_wait' => 180,
    'timeout' => 240,
];
