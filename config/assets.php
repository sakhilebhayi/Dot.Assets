<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dot.Assets platform settings
    |--------------------------------------------------------------------------
    | Settings that belong to this platform only. The ecosystem-wide ones live in config/ecosystem.php, config/dotsso.php and config/security.php.
    */

    // Where critical events are e-mailed (a notice that failed every retry; later, a reconcile mismatch). Empty = log only.
    'alerts' => [
        'email' => env('ASSETS_ALERT_EMAIL'),
    ],

];
