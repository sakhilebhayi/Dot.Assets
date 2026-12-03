<?php

return [
    /*
    | The symbol printed before an amount. Money is stored as whole cents; the register works in one currency per installation until an organisation
    | setting for it exists.
    */
    'currency_symbol' => env('ASSETS_CURRENCY_SYMBOL', 'R'),

    // Rows per page in the register and the audit trail, and the most rows one export may hold.
    'per_page' => 25,
    'export_limit' => 50000,
];
