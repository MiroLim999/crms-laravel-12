<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Unsubmitted aligned pages are civil registry scans; do not keep them around.
// A run still going when the next is due is let finish: the next one waits.
Schedule::command('documents:prune-pages')->hourly()->withoutOverlapping();

// Saved records' files are encrypted when saved; this catches any left plain
// (saved before encryption, or while it failed).
Schedule::command('crms:encrypt-files')->dailyAt('02:30')->withoutOverlapping();
