<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'patient_web' => [
            'driver' => 'session',
            'provider' => 'patients',
        ],

        'staff' => [
            'driver' => 'sanctum',
            'provider' => 'staff',
        ],

        'staff_web' => [
            'driver' => 'session',
            'provider' => 'staff',
        ],

        'patient' => [
            'driver' => 'sanctum',
            'provider' => 'patients',
        ],

        /*
         * LEGACY — do not use `auth:sanctum` on any route.
         *
         * Sanctum's service provider injects this guard whether or not it is
         * declared here, and it does so with a null provider. A null provider
         * makes Sanctum's hasValidProvider() check pass for EVERY tokenable
         * model, so `auth:sanctum` accepts a clinic-staff token on a patient
         * endpoint and vice versa. It is declared explicitly so the
         * permissiveness is visible during config review instead of hidden
         * inside a vendor provider.
         *
         * Use the role-scoped guards above: `auth:patient` or `auth:staff`.
         * tests/Feature/Api/RouteGuardArchitectureTest.php enforces this.
         */
        'sanctum' => [
            'driver' => 'sanctum',
            'provider' => null,
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\User::class,
        ],

        'staff' => [
            'driver' => 'eloquent',
            'model' => App\Models\ClinicStaff::class,
        ],

        'patients' => [
            'driver' => 'eloquent',
            'model' => App\Models\Patient::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | "Remember Me" Duration
    |--------------------------------------------------------------------------
    |
    | Number of days a "remember me" cookie stays valid for the `web` (System
    | Admin) and `patient_web` guards. Deliberately excludes `staff_web`:
    | clinic staff sign in on shared clinic workstations, where a persistent
    | cookie would leave the next employee authenticated as the previous one.
    |
    */

    'remember_ttl_days' => (int) env('REMEMBER_ME_TTL_DAYS', 20),

];
