<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How many days to keep email_logs rows before the scheduled model:prune
    | command deletes them. With 0, the app keeps all the rows.
    |
    */

    'retention_days' => (int) env('EMAIL_LOG_RETENTION_DAYS', 90),

];
