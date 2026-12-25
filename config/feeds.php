<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sync Interval
    |--------------------------------------------------------------------------
    |
    | How often, in minutes, the scheduler asks the queue worker to sync every
    | feed. Valid values are 5, 6, 10, 12, 15, 20, 30 and 60. Any other value
    | syncs every 15 minutes and logs a warning on each run.
    |
    */

    'sync_interval' => env('FEED_SYNC_INTERVAL', 15),

];
