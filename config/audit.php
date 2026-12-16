<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Audit Log Retention (Days)
    |--------------------------------------------------------------------------
    | Audit log rows older than this number of days are pruned daily.
    */
    'retention_days' => max(1, (int) env('AUDIT_LOG_RETENTION_DAYS', 365)),

    /*
    |--------------------------------------------------------------------------
    | Email Breach Check History Retention (Days)
    |--------------------------------------------------------------------------
    | Rows in breach_checks older than this number of days are pruned daily.
    */
    'breach_check_retention_days' => max(1, (int) env('BREACH_CHECK_RETENTION_DAYS', 90)),
];
