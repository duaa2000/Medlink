<?php

return [

    /*
    |--------------------------------------------------------------------------
    | System Admin Seed Account
    |--------------------------------------------------------------------------
    |
    | DatabaseSeeder reads the admin account's credentials from here instead
    | of hard-coding them, so the real password never lands in version
    | control. Set these in the local .env — never commit real values.
    |
    */

    'admin' => [
        'name' => env('SEED_ADMIN_NAME'),
        'email' => env('SEED_ADMIN_EMAIL'),
        'password' => env('SEED_ADMIN_PASSWORD'),
    ],

];
