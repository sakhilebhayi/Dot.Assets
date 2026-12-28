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

    /*
    | P6: support. A resolved call nobody answers is closed after `auto_close_days` days; a closed call can be reopened for `reopen_days` days (after that the
    | person logs a new call and names the old one). A call list shows `calls_per_page` at a time. Service levels, hours and holidays are data, not config.
    */
    'support' => [
        'auto_close_days' => (int) env('ASSETS_SUPPORT_AUTO_CLOSE_DAYS', 5),
        'reopen_days' => (int) env('ASSETS_SUPPORT_REOPEN_DAYS', 7),
        'evaluate_every_minutes' => 5,
    ],

    /*
    | P9: where critical events (a reconcile mismatch, a notice that failed every retry, a backup that did not verify) are e-mailed. Empty means they are only logged.
    | At most one mail an hour for the same subject.
    */
    'alerts' => [
        'email' => env('ASSETS_ALERT_EMAIL'),
    ],

    /*
    | P9: operations. Backups are taken to the private disk under `backups/`, the newest `backup_keep` kept. Capacity snapshots are kept for `capacity_keep_days`.
    | Availability counts a gap longer than `gap_minutes` between two heartbeats as an unplanned outage, found when the service resumed. A storage quota warns at
    | each of `storage_warn_percent`. Retention periods are data (per organisation); the default is 0, which keeps everything.
    */
    'operations' => [
        'backup_disk' => env('ASSETS_BACKUP_DISK', 'local'),
        'backup_directory' => 'backups',
        'backup_keep' => (int) env('ASSETS_BACKUP_KEEP', 14),
        // EA round 2: encrypt backups at rest with a key derived from APP_KEY (BackupCipher). Off by default: switching it on means the backup cannot be opened without APP_KEY.
        'backup_encrypt' => (bool) env('ASSETS_BACKUP_ENCRYPT', false),
        'capacity_keep_days' => 800,
        'heartbeat_minutes' => 5,
        'gap_minutes' => 15,
        // Heartbeats older than this are folded into one row a day by assets:retention-prune (the first sign of life ever recorded is kept).
        'probe_days' => (int) env('ASSETS_PROBE_DAYS', 90),
        'storage_warn_percent' => [80, 95],
        'default_quota_bytes' => (int) env('ASSETS_DEFAULT_QUOTA_BYTES', 5 * 1024 * 1024 * 1024),
    ],

    /*
    | P10: the document library. The largest file that can be attached (bytes). A file is identified by its content, never by its name.
    */
    'documents' => [
        'max_bytes' => (int) env('ASSETS_DOCUMENT_MAX_BYTES', 15 * 1024 * 1024),
    ],

    /*
    | P11: the REST API. Requests a minute per token (writes have their own, lower limit), and a floor per address so a flood of bad tokens is slowed too.
    | Webhooks: a delivery is tried `webhook_attempts` times, waiting longer each time; an endpoint that fails `webhook_disable_after` deliveries in a row is switched off.
    | SMS: `sms_driver` is "none" until the owner chooses a provider; "fake" records messages in the log (tests and demos only).
    */
    'api' => [
        'per_minute' => (int) env('ASSETS_API_PER_MINUTE', 120),
        'writes_per_minute' => (int) env('ASSETS_API_WRITES_PER_MINUTE', 30),
        'ip_per_minute' => (int) env('ASSETS_API_IP_PER_MINUTE', 600),
    ],
    'webhooks' => [
        'attempts' => 6,
        'backoff_minutes' => [1, 5, 30, 120, 360],
        'disable_after' => 10,
        'timeout_seconds' => 8,
        'secret_overlap_hours' => 24,
        'max_endpoints' => 10,
    ],
    /*
    | Equipment delivered on a purchase order in Dot.Finance opens a new asset here with its details filled in. Off unless this is on, together with Dot Connect
    | here and FINANCE_ASSETS_LINK_ENABLED in Dot.Finance.
    */
    'from_finance' => [
        'enabled' => (bool) env('ASSETS_FROM_FINANCE_ENABLED', false),
    ],
    'sms' => [
        'driver' => env('ASSETS_SMS_DRIVER', 'none'),
    ],
    'sources' => [
        'max_bytes' => (int) env('ASSETS_SOURCE_MAX_BYTES', 25 * 1024 * 1024),
        'max_sources' => 10,
        'disable_after' => 5,
    ],
];
