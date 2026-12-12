<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    | Toggle optional modules on or off without dropping database tables or data.
    | Disabled module endpoints return HTTP 404 and scheduled jobs are skipped.
    */
    'brand_protection' => filter_var(env('FEATURE_BRAND_PROTECTION', false), FILTER_VALIDATE_BOOLEAN),
];
