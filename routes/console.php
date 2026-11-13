<?php

use App\Console\Commands\PublishDueScheduledPostsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keep scheduler locks out of PostgreSQL so idle database connections can suspend.
// Production currently runs a single app replica; file locks are local to that replica.
Schedule::useCache('file');

// Check for due posts every 10 minutes instead of waking the database each minute.
Schedule::command(PublishDueScheduledPostsCommand::class)->everyTenMinutes()->withoutOverlapping();
