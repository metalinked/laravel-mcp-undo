<?php

return [

    // Table that holds the change log. Set it before running the migration.
    'table' => 'mcp_undo_changes',

    /*
     * Undoing a creation deletes the record, and is refused when other records
     * point at it. List here the models that can be deleted even then, or '*'.
     */
    'delete_even_if_used' => [],

    /*
     * Columns that are never compared or restored by an update, on top of the
     * model's created_at and updated_at. Useful for counters such as "views".
     */
    'ignore' => [],

    /*
     * Tables that automatic recording neither records nor warns about: the
     * ones Laravel and its packages write on their own, activity logs included, so
     * that an undo never erases history.
     */
    'ignore_tables' => [
        'activity_log', 'audits', 'authentication_log', 'pulse_aggregates', 'pulse_entries', 'pulse_values', 'revisions',
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations',
        'oauth_access_tokens', 'oauth_refresh_tokens', 'personal_access_tokens', 'sessions',
        'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
    ],

    /*
     * An undo runs your model events, so a listener could send an email or a
     * notification again. They are stopped, queued ones too, unless this is true.
     */
    'send_messages' => false,

    /*
     * How many days a change can be undone. Older ones are deleted, once a day by
     * the scheduler and also little by little as new ones arrive. Null keeps them forever.
     */
    'keep_days' => env('MCP_UNDO_KEEP_DAYS', 30),

    /*
     * Encrypt the values in the log with the application key. Changes already
     * logged can be read whatever this says.
     */
    'encrypt' => true,

    /*
     * The most rows that one statement, and one whole tool call, can write and
     * still be recorded. Over that, the change cannot be undone.
     */
    'max_rows' => 1000,
    'max_rows_per_call' => 10000,

    /*
     * Columns whose values mcp_undo_list_changes never shows to the agent, on top of
     * each model's $hidden. They are still stored, so they can be restored.
     */
    'redact' => ['password', 'remember_token'],

];
