<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | The queue webhook deliveries run on. A delivery waits on someone else's
    | server, so a queue of its own keeps slow receivers away from operations
    | and mail: set WEBHOOK_QUEUE=webhooks once a worker runs with
    | --queue=webhooks (or --queue=default,webhooks). Without such a worker
    | nothing would send them, so the default stays the default queue.
    |
    */

    'queue' => env('WEBHOOK_QUEUE', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks Per Account
    |--------------------------------------------------------------------------
    |
    | How many webhooks one account may have, and how many platform-wide
    | webhooks there may be. Each change sends one delivery to every webhook
    | that wants it.
    |
    */

    'per_account' => max(1, (int) env('WEBHOOKS_PER_ACCOUNT', 10)),

];
