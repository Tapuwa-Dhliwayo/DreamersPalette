<?php

// Only the settings that differ from Livewire's defaults; the rest merges in from the package.
return [
    // The bar sits over the studio frame in the studio accent while a wire:navigate page loads.
    'navigate' => [
        'show_progress_bar' => true,
        'progress_bar_color' => 'var(--studio-accent, #2299dd)',
    ],
];
