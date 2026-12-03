<?php

use App\Sso\AssetsProvisioner;

/*
 * Dot.Assets' own choices for the shared sign-in package (packages/dot-sso-client). Everything else, including
 * DOTSSO_ENABLED (default false) and the session guard (the package defaults it to `web`), comes from the package.
 */
return [
    'provisioner' => AssetsProvisioner::class,

    // An account is created for a person InfoDot vouches for (INFODOT_PROVISION_USERS).
    'auto_provision' => (bool) env('DOTSSO_AUTO_PROVISION', env('INFODOT_PROVISION_USERS', true)),

    'landing' => '/dashboard',

    // A deep link is only ever a same-origin path (the package enforces that). The deny-list names the machine and
    // sign-in doors so a link can never point at them.
    'deep_link' => [
        'allow' => ['#^/#'],
        'deny' => ['#^/(sso|login|register|logout|forgot-password|reset-password|auth|oauth|two-factor-challenge|user/confirm|webhooks|api|livewire|csp-report|up|ready)(/|\?|$)#i'],
    ],

    // Nothing extra is exempt: /api, /csp-report, /up and /ready are fixed machine paths in the package or public pages.
    'allow_paths' => [],
];
