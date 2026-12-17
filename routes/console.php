<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Commands
|--------------------------------------------------------------------------
|
| All recurring background tasks for this application are registered here.
| Run `php artisan schedule:list` to see the full schedule.
| Make sure your server cron runs: * * * * * php artisan schedule:run
|
*/

// ── Plan expiry ───────────────────────────────────────────────────────────
// Queue warning emails for subscriptions expiring within 5 days, and
// mark truly expired subscriptions as expired.
Schedule::command('plans:check-expiry --days=5')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Scheduled plans:check-expiry failed.');
    });

// ── Advertisement expiry ──────────────────────────────────────────────────
// Auto-expire advertisements whose end_date has passed.
Schedule::command('ads:expire')
    ->dailyAt('00:30')
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Scheduled ads:expire failed.');
    });

// ── Bid slot auctions ────────────────────────────────────────────────────
// Resolve bid auctions whose 1-hour bidding window has closed (applies to
// before_match, halftime, and fulltime alike).
Schedule::command('bids:resolve-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Scheduled bids:resolve-expired failed.');
    });

// ── Idempotency keys ──────────────────────────────────────────────────────
// Drop expired idempotency records so the table doesn't grow forever.
Schedule::call(fn () => \App\Models\IdempotencyKey::where('expires_at', '<', now())->delete())
    ->name('idempotency:prune')
    ->hourly();

// General campaigns end after their chosen number of matches; league campaigns end with the league season.
Schedule::command('ads:close-finished-campaigns')->hourly()->withoutOverlapping();

// ── Ad slot reminders ─────────────────────────────────────────────────────
// Eligible advertisers hear when slots open and when they close in 7 days, today or 4 hours.
// Every 10 minutes so the 4-hour notice lands close to the mark; each stage is sent once per match/league.
Schedule::command('ads:notify-slots')->everyTenMinutes()->withoutOverlapping()->runInBackground()
    ->onFailure(fn () => \Illuminate\Support\Facades\Log::error('Scheduled ads:notify-slots failed.'));

// League fixtures: scores are averaged from the linked broadcaster matches when they complete; this catches later goal corrections.
Schedule::command('leagues:sync-fixtures')->hourly()->withoutOverlapping()->runInBackground()
    ->onFailure(fn () => \Illuminate\Support\Facades\Log::error('Scheduled leagues:sync-fixtures failed.'));

// ── Facebook live views ───────────────────────────────────────────────────
// Poll concurrent viewers for matches streaming to a connected Facebook Page.
Schedule::command('facebook:poll-views')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Illuminate\Support\Facades\Log::error('Scheduled facebook:poll-views failed.');
    });

// Revenue figures and payout statuses.
Schedule::call(fn () => app(\App\Services\PayoutService::class)->settle())
    ->name('payouts:settle')->everyFifteenMinutes()->withoutOverlapping();
