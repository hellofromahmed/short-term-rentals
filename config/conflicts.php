<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Waiting Period Before An Email
    |--------------------------------------------------------------------------
    |
    | How many minutes a new conflict waits before the host is told, so that a
    | false alarm can disappear first. Keep it longer than the sync interval.
    | A value that is not a number means 30; a negative one means 0.
    |
    */

    'notify_after_minutes' => env('CONFLICT_NOTIFY_AFTER_MINUTES', 30),

];
