<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Annual Leave Policy
    |--------------------------------------------------------------------------
    | Centralized annual leave quota and minimum tenure requirement (in months)
    | applied equally to all employees including vendor employees.
    */
    'annual_quota' => (int) env('LEAVE_ANNUAL_QUOTA', 12),
    'min_tenure_months' => (int) env('LEAVE_MIN_TENURE_MONTHS', 12),
];
