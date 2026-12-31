<?php

use App\Jobs\Email\CleanupOldEmailLogsJob;
use App\Jobs\Email\SendAdminDigestJob;
use App\Jobs\MarkCartsAbandonedJob;
use App\Jobs\RecalculateDailyStatisticsJob;
use App\Jobs\Reminder\ProcessRemindersJob;
use App\Jobs\Reminder\ProcessRentalReturnRemindersJob;
use App\Jobs\Sms\CleanupOldSmsLogsJob;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Unified Reminder System
|--------------------------------------------------------------------------
|
| Single configurable job for all SMS + Email reminders and follow-ups.
| Configuration is managed via Admin Panel → Reminder Config.
|
*/

// Unified reminder processing (SMS + Email)
// Reads configuration from reminder_configs table
// Runs: Every hour
Schedule::job(new ProcessRemindersJob)
    ->hourly()
    ->withoutOverlapping()
    ->name('reminders:process')
    ->onOneServer();

// Rental return reminders (Email only) — "due tomorrow" + "overdue" for
// in_progress orders. Day-granularity source column (order_items.end_date),
// so daily is sufficient — see ProcessRentalReturnRemindersJob's own
// docblock for why this is a separate job, not a ProcessRemindersJob config.
Schedule::job(new ProcessRentalReturnRemindersJob)
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->name('reminders:rental-return')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Email System Scheduled Jobs
|--------------------------------------------------------------------------
*/

// Send daily admin digest with statistics
// Runs: Daily at 8:00 AM
Schedule::job(new SendAdminDigestJob)
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->name('email:admin-digest')
    ->onOneServer();

// Cleanup old email logs (GDPR 90-day retention)
// Runs: Daily at 2:00 AM
Schedule::job(new CleanupOldEmailLogsJob)
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->name('email:cleanup-logs')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| SMS System Scheduled Jobs
|--------------------------------------------------------------------------
*/

// Cleanup old SMS logs (GDPR 90-day retention)
// Runs: Daily at 2:30 AM (30 minutes after email cleanup)
Schedule::job(new CleanupOldSmsLogsJob)
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->name('sms:cleanup-logs')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Rental System
|--------------------------------------------------------------------------
*/

// Release expired rental holds to free up inventory
// Runs: Every 5 minutes
Schedule::command('rentals:release-expired-holds')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('rentals:release-expired-holds')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Order System
|--------------------------------------------------------------------------
*/

// Cancel pending_payment orders past their expires_at TTL
// Runs: Every 5 minutes
Schedule::command('orders:cleanup-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('orders:cleanup-expired')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Cart System
|--------------------------------------------------------------------------
*/

// Delete closed customer inquiries past each company's retention period (GDPR)
// Runs: Daily at 2:15 AM
Schedule::command('inquiries:prune --force')
    ->dailyAt('02:15')
    ->withoutOverlapping()
    ->name('inquiries:prune')
    ->onOneServer();

// Delete carts the customer has not used for 7 days
// Runs: Every 5 minutes, so that a cart never waits noticeably longer than promised
Schedule::command('carts:delete-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('carts:delete-expired')
    ->onOneServer();

// Delete carts with the old status 'abandoned' (nothing sets it any more) older than 7 days
// Runs: Daily at 2:00 AM (alongside GDPR email log cleanup)
Schedule::command('carts:cleanup-abandoned')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->name('carts:cleanup-abandoned')
    ->onOneServer();

// Statistics: count a 30-minute break in using a cart (cart.abandoned); the cart itself is not changed
// Runs: Every 5 minutes
Schedule::job(new MarkCartsAbandonedJob)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('carts:mark-abandoned')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Analytics System
|--------------------------------------------------------------------------
*/

// Delete analytics events older than 13 months (GDPR retention)
// Runs: Monthly (first of month at midnight)
Schedule::command('analytics:prune')
    ->monthly()
    ->withoutOverlapping()
    ->name('analytics:prune')
    ->onOneServer();

// Roll up raw events into hourly aggregation buckets (default: previous 2 hours)
// For catch-up after downtime: php artisan analytics:rollup-hourly --hours=24
Schedule::command('analytics:rollup-hourly')
    ->hourly()
    ->withoutOverlapping(5)
    ->name('analytics:rollup-hourly')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Horizon
|--------------------------------------------------------------------------
*/

// Required for Horizon metrics dashboard (throughput/runtime graphs)
// Without this, Horizon shows blank charts even when queue is healthy
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->name('horizon:snapshot')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Tenant Lifecycle — Purge
|--------------------------------------------------------------------------
|
| Anonymize PII and soft-delete closed organizations past their purge_after date.
| Legal records (orders, payments, rentals) are retained — already anonymized.
| Retention: config/retention.php (legal_records_years = 6 per Art. 112 VAT).
|
*/

// Finalize Closing organizations past their grace window (closing_grace_days = 14)
// Transitions eligible orgs from Closing → Closed; observer sets closed_at + purge_after.
// Runs: Daily at 02:30 AM (before purge at 03:00)
Schedule::command('organizations:finalize-closing --force')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->name('organizations:finalize-closing')
    ->onOneServer();

// Purge closed organizations (PII anonymization + soft-delete)
// Runs: Daily at 03:00 AM (low-traffic window)
Schedule::command('organizations:purge --force')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->name('organizations:purge')
    ->onOneServer();

// Delete tenant data-export ZIPs past their retention window (GDPR art. 5(1)(e)).
// Signed URLs expire in 7 days; files are removed after retention.export_files_days.
Schedule::command('organizations:cleanup-exports')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->name('organizations:cleanup-exports')
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Statistics System
|--------------------------------------------------------------------------
*/

// Recalculate today + yesterday snapshots every hour
// Keeps statistics_daily_snapshots fresh for all UI consumers
// Runs: Hourly
Schedule::call(function () {
    dispatch(new RecalculateDailyStatisticsJob(Carbon::yesterday()));
    dispatch(new RecalculateDailyStatisticsJob(Carbon::today()));
})->hourly()->name('statistics-recalculate')->withoutOverlapping();
