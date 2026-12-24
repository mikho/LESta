<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How long the panel keeps what would otherwise grow without limit. The
    | scheduler removes older rows every day. An operation is kept past its
    | days while it is the newest one for a resource that still exists, since
    | the resource's status is read from it. What an operation read back from
    | a node (a file's content, log lines) is cleared after the hours below,
    | long before the operation row itself goes.
    |
    */

    'operations_days' => (int) env('RETENTION_OPERATIONS_DAYS', 90),

    'operation_data_hours' => (int) env('RETENTION_OPERATION_DATA_HOURS', 24),

    // The file manager's and log viewer's read-back (a file's content, log lines) goes much
    // sooner: the page reads it within seconds, and a file can be several MB.
    'file_data_minutes' => (int) env('RETENTION_FILE_DATA_MINUTES', 15),

    'cron_executions_days' => (int) env('RETENTION_CRON_EXECUTIONS_DAYS', 30),

    'audit_events_days' => (int) env('RETENTION_AUDIT_EVENTS_DAYS', 730),

    'access_tokens_days' => (int) env('RETENTION_ACCESS_TOKENS_DAYS', 1),

    'failed_jobs_days' => (int) env('RETENTION_FAILED_JOBS_DAYS', 30),

    'usage_snapshots_days' => (int) env('RETENTION_USAGE_SNAPSHOTS_DAYS', 90),

    // Counted from when an invitation or an API token expired.
    'invitations_days' => (int) env('RETENTION_INVITATIONS_DAYS', 30),

    'api_tokens_days' => (int) env('RETENTION_API_TOKENS_DAYS', 30),

    // Usage collections, service actions and agent upgrades, with their operations.
    'node_actions_days' => (int) env('RETENTION_NODE_ACTIONS_DAYS', 90),

];
