<?php

return [

    // Table that holds the change log. Set it before running the migration.
    'table' => 'mcp_undo_changes',

    /*
     * Undoing a creation deletes the record, and is refused when other records
     * point at it. List here the models that can be deleted even then, or '*'. What
     * the database or your model deletes with them is lost.
     */
    'delete_even_if_used' => [],

    /*
     * Columns that are never compared or restored by an update, on top of the
     * model's created_at and updated_at. Useful for counters such as "views".
     */
    'ignore' => [],

    /*
     * Tables of yours that are neither recorded nor warned about, such as your own
     * activity log, so that an undo never erases history. The ones that Laravel and
     * common packages write on their own are always skipped, and need not be here.
     */
    'ignore_tables' => [],

    /*
     * Tables to record even though the package skips their name, for example if
     * "revisions" or "jobs" holds content of your application.
     */
    'record_tables' => [],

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
