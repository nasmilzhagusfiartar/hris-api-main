<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Audit Log Retention (Days)
    |--------------------------------------------------------------------------
    | Audit log rows older than this number of days are pruned daily.
    */
    'retention_days' => max(1, (int) env('AUDIT_LOG_RETENTION_DAYS', 365)),
];
