<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API token
    |--------------------------------------------------------------------------
    |
    | The one bearer token of the JSON API. Whoever holds it can read, change and
    | delete everything. While it is empty or shorter than 32 characters, every
    | API request is refused. Make one with `openssl rand -hex 32`.
    |
    */

    'token' => env('API_TOKEN'),

];
