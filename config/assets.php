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

    /*
    | P2: the limits of an import. A file over any of them is refused with a plain reason before anything is read into the database. The XLSX limits
    | guard against a small file that expands into gigabytes (a "zip bomb"): entry count, total unpacked size and the unpacked-to-packed ratio.
    */
    'import' => [
        'max_bytes' => (int) env('ASSETS_IMPORT_MAX_BYTES', 20 * 1024 * 1024),
        'max_rows' => (int) env('ASSETS_IMPORT_MAX_ROWS', 100000),
        'max_columns' => 120,
        'max_cell_chars' => 2000,
        'xlsx_max_entries' => 300,
        'xlsx_max_unpacked_bytes' => 300 * 1024 * 1024,
        'xlsx_max_ratio' => 200,
        'xlsx_max_shared_strings' => 600000,
        // The report keeps this many lines; the counts stay exact beyond it.
        'issues_stored_max' => 20000,
        'chunk' => 500,
        'preview_rows' => 5,
        // Where uploaded files are kept: a private disk, never served.
        'disk' => env('ASSETS_IMPORT_DISK', 'local'),
        'directory' => 'imports',
    ],
];
