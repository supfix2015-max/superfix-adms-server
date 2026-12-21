<?php

return [
    // Keep site-specific exclusions outside version control. Preserve leading zeroes.
    'excluded' => array_values(array_filter(array_map('trim', explode(',',
        (string) env('ZKTECO_FINGERPRINT_EXCLUDED_BADGES', ''))), static fn($s)=>$s!=='')),
];
