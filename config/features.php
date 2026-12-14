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
    'global_search' => filter_var(env('FEATURE_GLOBAL_SEARCH', false), FILTER_VALIDATE_BOOLEAN),
    'departments_crud' => filter_var(env('FEATURE_DEPARTMENTS_CRUD', false), FILTER_VALIDATE_BOOLEAN),
    'teams' => filter_var(env('FEATURE_TEAMS', false), FILTER_VALIDATE_BOOLEAN),
    'project_tasks' => filter_var(env('FEATURE_PROJECT_TASKS', false), FILTER_VALIDATE_BOOLEAN),
];
