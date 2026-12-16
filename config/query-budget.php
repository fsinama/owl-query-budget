<?php

return [

    /*
     | null enables the middleware in the "local" and "testing" environments
     | only. Set QUERY_BUDGET_ENABLED to true or false to force it.
     */
    'enabled' => env('QUERY_BUDGET_ENABLED'),

    /*
     | Default budget of a request. Use null to remove a limit.
     |   queries     maximum number of SQL queries
     |   time_ms     maximum time spent in SQL, in milliseconds
     |   duplicates  maximum number of times one query shape may repeat
     |               (the signature of an N+1 loop)
     | A route overrides them with middleware parameters:
     |   ->middleware('query.budget:10,50,2')
     */
    'budget' => [
        'queries' => 30,
        'time_ms' => 250,
        'duplicates' => 5,
    ],

    /*
     | What happens when a request goes over budget:
     |   "log"        writes a warning and lets the response through
     |   "exception"  throws QueryBudgetExceeded, so the request and its
     |                feature test fail
     */
    'action' => env('QUERY_BUDGET_ACTION', 'log'),

    // Log channel of the warning. null uses the default channel.
    'log_channel' => env('QUERY_BUDGET_LOG_CHANNEL'),

    // Adds X-Query-Budget-* headers to every measured response.
    'headers' => true,

    // Request paths that are never measured (Str::is patterns).
    'ignore_paths' => [
        'telescope*',
        'horizon*',
        '_debugbar*',
    ],

    // Regular expressions of SQL statements that are not counted.
    'ignore_queries' => [
        // '/^select .* from "jobs"/i',
    ],

];
