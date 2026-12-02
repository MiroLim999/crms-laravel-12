<?php

return [

    /*
    |--------------------------------------------------------------------------
    | First-run setup
    |--------------------------------------------------------------------------
    |
    | There is no default account. While no account exists, every page leads to
    | the Set up CRMS page, where the Super Admin's name, email and password are
    | chosen once. By default that page only opens on the CRMS computer itself,
    | so another PC on the network cannot claim the account first. Docker turns
    | this off, since requests arrive from Docker's own network address: the
    | page then asks for a one-time token that only the CRMS computer can read
    | (php artisan crms:setup-token).
    |
    */

    'setup' => [
        'local_only' => (bool) env('CRMS_SETUP_LOCAL_ONLY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trusted host names
    |--------------------------------------------------------------------------
    |
    | Outside APP_ENV=local, a request whose Host header is not APP_URL's host
    | (or a subdomain of it) or one of these names is refused, so links Laravel
    | builds cannot be pointed at another site. Comma-separated host names or
    | IP addresses, e.g. "localhost,127.0.0.1,192.168.1.20".
    |
    */

    'trusted_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CRMS_TRUSTED_HOSTS', 'localhost,127.0.0.1')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | OCR Review Threshold
    |--------------------------------------------------------------------------
    |
    | Fields returned below this confidence are flagged for review. Confidence is
    | the model's certainty in its own output, not accuracy, so this is a review
    | prompt and never a quality guarantee.
    |
    */

    'confidence_review_threshold' => env('CRMS_CONFIDENCE_THRESHOLD', 80.0),

    /*
    |--------------------------------------------------------------------------
    | Registry Reporting Timezone
    |--------------------------------------------------------------------------
    |
    | Database timestamps remain UTC, while dashboard day and month boundaries
    | follow the civil registry's local working day.
    |
    */

    'reporting_timezone' => env('CRMS_REPORTING_TIMEZONE', 'Asia/Manila'),

    /*
    |--------------------------------------------------------------------------
    | Batch File Upload: how long an unfinished batch is kept
    |--------------------------------------------------------------------------
    |
    | A batch is kept on the server while it is worked on, so it can be resumed
    | after a reload or a crash. Its queued pages are kept with it (past the
    | usual 24 hours) until it has been left untouched this many days; then
    | documents:prune-pages removes it, its pages and their queued files.
    |
    */

    'scan_batches' => [
        'keep_days' => (int) env('CRMS_SCAN_BATCH_KEEP_DAYS', 7),
    ],

    /*
    | Content-Security-Policy (App\Http\Middleware\SecurityHeaders): "enforce"
    | (the browser blocks what the policy does not allow), "report-only" (it
    | only warns in the console, for checking a change) or "off".
    */
    'csp' => env('CRMS_CSP', 'enforce'),

    /*
    | How long a sign-in lasts (App\Http\Middleware\EnsureSessionIsCurrent,
    | resources/js/idle-signout.js).
    |
    | idle_minutes: signed out after this long without a click or a key press.
    | A page that only checks something in the background (the OCR service's
    | status, a batch's "still here") does not count as being used, so a PC
    | left on such a page is signed out too. The browser warns a minute before.
    |
    | max_hours: signed out this long after signing in, however busy, so one
    | sign-in never lasts for days.
    |
    | SESSION_LIFETIME must not be shorter than idle_minutes.
    */
    'session' => [
        'idle_minutes' => max(1, (int) env('CRMS_IDLE_MINUTES', 30)),
        'max_hours' => max(1, (int) env('CRMS_SESSION_MAX_HOURS', 12)),
    ],

    /*
    | Saved records' files (scans, page images, line crops) are encrypted on
    | disk with a key made from APP_KEY (App\Support\FileVault). Losing APP_KEY
    | loses them: keep a copy of .env with the backups' passphrase.
    */
    'encrypt_files' => (bool) env('CRMS_ENCRYPT_FILES', true),

];
