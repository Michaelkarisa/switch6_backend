<?php

use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\AdvertisementAnalyticsController;
use App\Http\Controllers\Api\V1\AdvertisementController;
use App\Http\Controllers\Api\V1\AdvertisementStreamController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClubController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ClubLeagueManagementController;
use App\Http\Controllers\Api\V1\DownloadController;
use App\Http\Controllers\Api\V1\FacebookConnectionController;
use App\Http\Controllers\Api\V1\GoalController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\AdvertiserBidsController;
use App\Http\Controllers\Api\V1\LeagueBidController;
use App\Http\Controllers\Api\V1\LeagueCampaignController;
use App\Http\Controllers\Api\V1\LeagueController;
use App\Http\Controllers\Api\V1\UserAccountController;
use App\Http\Controllers\Api\V1\UserNotificationController;
use App\Http\Controllers\Api\V1\LineupController;
use App\Http\Controllers\Api\V1\MatchAnalyticsController;
use App\Http\Controllers\Api\V1\MatchBidController;
use App\Http\Controllers\Api\V1\MatchController;
use App\Http\Controllers\Api\V1\MatchViewsController;
use App\Http\Controllers\Api\V1\MatchReplayController;
use App\Http\Controllers\Api\V1\LeagueFixtureController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentCallbackController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\PrivacyController;
use App\Http\Controllers\Api\V1\PlayerController;
use App\Http\Controllers\Api\V1\RefereeController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RevenueController;
use App\Http\Controllers\Api\V1\BroadcasterRankController;
use App\Http\Controllers\Api\V1\ShareLineupController;
use App\Http\Controllers\Api\V1\StreamEventController;
use App\Http\Controllers\Api\V1\StreamSessionController;
use Illuminate\Support\Facades\Route;

// ─────────────────────────────────────────────────────────────────────────────
// Auth (public — no token required)
// rate.limit:10,1  — brute-force protection
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('v1/auth')->middleware(['rate.limit:10,1'])->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login',    [AuthController::class, 'login']);
    Route::post('verify-email',        [AuthController::class, 'verifyEmail']);
    Route::post('resend-verification', [AuthController::class, 'resendVerification']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Public read — near-realtime, NO cache, high rate limit
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('v1')->middleware(['rate.limit:120,1'])->group(function () {
    Route::get('matches',                         [MatchController::class, 'index']);
    Route::get('matches/paginated',               [MatchController::class, 'paginated']);
    Route::get('matches/live',                    [MatchController::class, 'live']);
    Route::get('matches/upcoming',                [MatchController::class, 'upcoming']);
    Route::get('matches/completed',               [MatchController::class, 'completed']);
    Route::get('matches/status/{status}',         [MatchController::class, 'byStatus']);
    Route::get('matches/league/{leagueName}',     [MatchController::class, 'byLeague']);
    Route::get('matches/{match}',                 [MatchController::class, 'show']);
    Route::get('mymatches/{author}',              [MatchController::class, 'byAuthor']);
    Route::get('lineups/by-match/{match}',        [LineupController::class, 'byMatch']);
    Route::get('ads/select',                      [AdvertisementController::class, 'select']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Reference data — cached, changes rarely
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('v1')->middleware(['rate.limit:60,1', 'cache.response:10'])->group(function () {
    Route::get('clubs',                           [ClubController::class, 'index']);
    Route::get('club/{identifier}',               [ClubController::class, 'showByIdentifier']);
    Route::get('leagues',                         [LeagueController::class, 'index']);
    Route::get('referees',                        [RefereeController::class, 'index']);
    Route::get('plans',                           [PlanController::class, 'index']);
    Route::get('plans/{plan}',                    [PlanController::class, 'show']);
});

// ─────────────────────────────────────────────────────────────────────────────
// System
// ─────────────────────────────────────────────────────────────────────────────
Route::get('v1/health',            [HealthController::class, 'index']);
Route::get('v1/download/{version?}', [DownloadController::class, 'downloadApk']);
Route::post('v1/payments/mpesa/callback', [PaymentCallbackController::class, 'mpesa']);
// Safaricom's answer to a receipt look-up; the signed query string (?v=&s=) says which verification it belongs to.
Route::post('v1/payments/mpesa/verification/result',  [PaymentCallbackController::class, 'verificationResult']);
Route::post('v1/payments/mpesa/verification/timeout', [PaymentCallbackController::class, 'verificationTimeout']);

// ─────────────────────────────────────────────────────────────────────────────
// Authenticated — ALL roles (broadcaster, advertiser, admin)
// ─────────────────────────────────────────────────────────────────────────────
// The web app polls GET /user/notifications every 5 s (no websockets), so it gets a roomier limit.
Route::prefix('v1/user')->middleware(['auth:sanctum', 'active.user', 'rate.limit:240,1'])->group(function () {
    Route::get('notifications', [UserNotificationController::class, 'index']);
    Route::get('settings',      [UserAccountController::class, 'showSettings']);
    Route::get('privacy',       [PrivacyController::class, 'show']);
});

// Public: versioned Terms and Privacy Policy.
Route::prefix('v1/legal')->middleware(['rate.limit:60,1'])->group(function () {
    Route::get('{type}',     [\App\Http\Controllers\Api\V1\LegalDocumentController::class, 'show'])->whereIn('type', ['terms', 'privacy']);
    Route::get('{type}/pdf', [\App\Http\Controllers\Api\V1\LegalDocumentController::class, 'pdf'])->whereIn('type', ['terms', 'privacy']);
});

// Public: how DimbaCast handles data (Kenya DPA 2019 transparency).
Route::prefix('v1/privacy')->middleware(['rate.limit:60,1'])->group(function () {
    Route::get('data-handling', [PrivacyController::class, 'dataHandling']);
});
Route::prefix('v1/user')->middleware(['auth:sanctum', 'active.user', 'rate.limit:30,1'])->group(function () {
    Route::put('settings', [UserAccountController::class, 'updateSettings']);
    Route::put('profile',  [UserAccountController::class, 'updateProfile']);
    Route::put('consents', [PrivacyController::class, 'updateConsent']);
});

// Sensitive: copies of personal data and account deletion are tightly rate limited.
Route::prefix('v1/user')->middleware(['auth:sanctum', 'active.user', 'rate.limit:5,10'])->group(function () {
    Route::get ('data-export',            [PrivacyController::class, 'export']);
    Route::post('account/delete/request', [PrivacyController::class, 'requestDeletion']);
    Route::post('account/delete/confirm', [PrivacyController::class, 'confirmDeletion']);
});

Route::prefix('v1')->middleware(['auth:sanctum', 'active.user', 'rate.limit:60,1'])->group(function () {
    // Facebook Page connection (for polling live viewer counts)
    Route::get   ('facebook/pages',        [FacebookConnectionController::class, 'index']);
    Route::get   ('facebook/connect',      [FacebookConnectionController::class, 'connect']);
    Route::delete('facebook/pages/{id}',   [FacebookConnectionController::class, 'destroy']);
    // Auth management
    Route::post('auth/logout',           [AuthController::class, 'logout']);
    Route::post('auth/change-password',  [AuthController::class, 'changePassword']);
    // Notifications
    Route::get('notifications',                      [NotificationController::class, 'index']);
    Route::get('notifications/unread',               [NotificationController::class, 'unread']);
    Route::get('notifications/count',                [NotificationController::class, 'count']);
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);
    Route::post('notifications/read-all',            [NotificationController::class, 'markAllRead']);
    Route::delete('notifications/{notification}',    [NotificationController::class, 'destroy']);
    // Plans & subscriptions
    Route::post('plans/{plan}/subscribe', [PlanController::class, 'subscribe'])->middleware('idempotency:300');
    Route::get ('billing/options',        [PlanController::class, 'billingOptions']);
    Route::post('match-passes',           [PlanController::class, 'buyMatchPass'])->middleware('idempotency:300');
    Route::get ('match-passes',           [PlanController::class, 'matchPasses']);
    Route::delete('subscriptions/{subscription}', [PlanController::class, 'cancel']);
    Route::get('subscriptions/current',           [PlanController::class, 'current']);
    Route::get('subscriptions/history',           [PlanController::class, 'history']);
    // Reports: trends + performance summaries (what you can run depends on your role)
    Route::get('reports',                         [ReportController::class, 'index']);
    Route::get('reports/{type}',                  [ReportController::class, 'show']);
    Route::get('reports/{type}/export',           [ReportController::class, 'export']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Broadcaster + Admin — match & lineup management
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('v1')->middleware(['auth:sanctum', 'active.user', 'rate.limit:30,1', 'idempotency:15'])->group(function () {
    // Matches
    Route::post  ('matches',                    [MatchController::class, 'store']);
    Route::get   ('leagues/{league}/fixtures',  [LeagueFixtureController::class, 'index']);
    Route::put   ('matches/{match}',            [MatchController::class, 'update']);
    Route::get   ('matches/{match}/analytics',  [MatchAnalyticsController::class, 'show']);
    Route::get   ('matches/{match}/replay',     [MatchReplayController::class, 'show']);
    Route::post  ('matches/{match}/status',     [MatchController::class, 'updateStatus']);
    Route::delete('delete-matches/{match}',     [MatchController::class, 'destroy']);
    // Lineups
    Route::post  ('lineups',                    [LineupController::class, 'storeMany']);
    Route::delete('lineups/by-match/{match}',   [LineupController::class, 'destroyByMatch']);
    // Goals / scorers
    Route::get   ('matches/{match}/goals',        [GoalController::class, 'index']);
    Route::post  ('matches/{match}/goals',        [GoalController::class, 'store']);
    Route::delete('matches/{match}/goals/latest', [GoalController::class, 'destroyLatest']);
    Route::delete('goals/{scorer}',               [GoalController::class, 'destroy']);
    // Clubs / players / leagues / referees (broadcaster CRUD)
    Route::post  ('clubs',              [ClubController::class, 'store']);
    Route::delete('clubs/{club}',       [ClubController::class, 'destroy']);
    Route::post  ('players',            [PlayerController::class, 'store']);
    Route::post  ('players/batch',      [PlayerController::class, 'batchStore']);
    Route::get   ('players/{player}',            [PlayerController::class, 'show']);
    Route::get   ('players/{player}/analytics',  [PlayerController::class, 'analytics']);
    Route::put   ('players/{player}',            [PlayerController::class, 'update']);
    Route::post  ('players/{player}/transfer',   [PlayerController::class, 'transfer']);
    Route::delete('players/{player}',   [PlayerController::class, 'destroy']);
    Route::get   ('clubs/lookup',       [ClubController::class, 'lookup']);
    Route::put   ('clubs/{club}/edit-policy', [ClubLeagueManagementController::class, 'setEditPolicy']);
    Route::post  ('league',             [LeagueController::class, 'store']);
    Route::post  ('referee',            [RefereeController::class, 'store']);
    // Owner-scoped club / league management (author_id = owner)
    Route::get   ('my-clubs',                    [ClubLeagueManagementController::class, 'myClubs']);
    Route::get   ('my-clubs/{club}',             [ClubLeagueManagementController::class, 'showClub']);
    Route::put   ('clubs/{club}',                [ClubLeagueManagementController::class, 'updateClub']);   // also transfers (author_id)
    Route::post  ('club-managers',               [ClubLeagueManagementController::class, 'storeManager']);
    Route::delete('club-managers/{manager}',     [ClubLeagueManagementController::class, 'destroyManager']);
    Route::get   ('my-leagues',                  [ClubLeagueManagementController::class, 'myLeagues']);
    Route::get   ('my-leagues/{league}',         [ClubLeagueManagementController::class, 'showLeague']);
    Route::put   ('leagues/{league}',            [ClubLeagueManagementController::class, 'updateLeague']); // also transfers (author_id)
    Route::delete('leagues/{league}',            [ClubLeagueManagementController::class, 'destroyLeague']);
    // Match views
    Route::post('match-views',          [MatchViewsController::class, 'store']);
    // Ad stream injection
    Route::get('matches/{match}/ad-stream', [AdvertisementStreamController::class, 'forMatch']);
    // Share lineup
    Route::post  ('share-lineups',                    [ShareLineupController::class, 'store']);
    Route::get   ('share-lineups',                    [ShareLineupController::class, 'index']); // shared with me
    Route::get   ('share-lineups/sent',                [ShareLineupController::class, 'sent']);
    Route::get   ('share-lineups/{shareLineup}/preview', [ShareLineupController::class, 'preview']);
    Route::post  ('share-lineups/{shareLineup}/import', [ShareLineupController::class, 'import']);
    Route::delete('share-lineups/{shareLineup}',       [ShareLineupController::class, 'destroy']);
    Route::get   ('broadcasters/search',               [ShareLineupController::class, 'searchBroadcasters']);
    // Role dashboards (admin has its own under /admin/dashboard)
    Route::get('advertiser/dashboard',  [DashboardController::class, 'advertiser']);
    Route::get('broadcaster/dashboard', [DashboardController::class, 'broadcaster']);
    // Broadcaster revenue tab
    Route::get('revenue',                       [RevenueController::class, 'index']);
    Route::get('revenue/matches/{match}',       [RevenueController::class, 'forMatch']);
    Route::get('revenue/{kind}/{id}/invoice',   [\App\Http\Controllers\Api\V1\PayoutController::class, 'invoice'])->whereIn('kind', ['match', 'league']);
});

// ─────────────────────────────────────────────────────────────────────────────
// Advertiser + Broadcaster + Admin — advertisement & payment management
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('v1')->middleware(['auth:sanctum', 'active.user', 'rate.limit:30,1'])->group(function () {
    // Advertisements (create, view, delete own)
    Route::get   ('ads',                           [AdvertisementController::class, 'index']);
    Route::get   ('ads/pricing',                   [AdvertisementController::class, 'pricing']);   // before ads/{advertisement}
    Route::post  ('ads',                           [AdvertisementController::class, 'store'])->middleware('idempotency:300');
    Route::post  ('ads/self',                      [AdvertisementController::class, 'storeSelf'])->middleware('idempotency:300');
    Route::post  ('ads/banner',                    [AdvertisementController::class, 'storeBanner'])->middleware('idempotency:300');
    Route::get   ('ads/self/usage',                [AdvertisementController::class, 'selfUsage']);
    Route::get   ('ads/{advertisement}',           [AdvertisementController::class, 'show']);
    Route::patch ('ads/{advertisement}/status',    [AdvertisementController::class, 'updateStatus']); // owner pause / resume
    Route::delete('ads/{advertisement}',           [AdvertisementController::class, 'destroy']);
    Route::get   ('ads/{advertisement}/analytics', [AdvertisementAnalyticsController::class, 'show']);
    Route::get   ('ads/{advertisement}/payments',  [PaymentController::class, 'index']);
    Route::post  ('ads/{advertisement}/payments',  [AdvertisementController::class, 'pay'])->middleware('idempotency:90'); // pay now / retry
    // Match bids (bid tab)
    Route::get ('match-bids/matches',    [MatchBidController::class, 'matches']);
    Route::get ('match-bids/base-price', [MatchBidController::class, 'basePrice']);
    Route::get ('match-bids/status',     [MatchBidController::class, 'status']);
    Route::post('match-bids',            [MatchBidController::class, 'store'])->middleware('idempotency:300');
    Route::get ('match-bids/my',         [MatchBidController::class, 'my']);
    // League sponsorship (vetted advertisers only)
    Route::get ('league-bids/leagues',   [LeagueBidController::class, 'leagues']);
    Route::get ('league-bids/status',    [LeagueBidController::class, 'status']);
    Route::post('league-bids',           [LeagueBidController::class, 'store'])->middleware('idempotency:300');
    Route::get ('league-bids/my',        [LeagueBidController::class, 'my']);
    Route::get ('league-campaigns',       [LeagueCampaignController::class, 'index']);
    Route::get ('league-campaigns/{ad}',  [LeagueCampaignController::class, 'show']);
    Route::get ('advertiser/bids',        [AdvertiserBidsController::class, 'index']);
    Route::get ('advertiser/bid-fee',     [AdvertiserBidsController::class, 'fee']);
    Route::get ('advertiser/profile',    [LeagueBidController::class, 'profile']);
    Route::post('advertiser/league-sponsor/apply', [LeagueBidController::class, 'apply']);
    //  payments
    Route::post('payments/{payment}/retry',    [PaymentController::class, 'retry'])->middleware('idempotency:90');
    // No customer-facing confirm: customers email their M-Pesa reference to support and an admin verifies it
    // (POST /v1/admin/payments/{payment}/confirm).
    Route::post('payments/{payment}/fail',     [PaymentController::class, 'fail']);
    Route::get ('payments/{payment}/status',   [PaymentController::class, 'status']);
    Route::get ('payments/my',                 [PaymentController::class, 'myPayments']);
});

// NOTE: All admin routes (/api/v1/admin/…) are defined in routes/admin.php
// which is registered alongside this file in bootstrap/app.php.


/*
|--------------------------------------------------------------------------
| Stream backend API routes
|--------------------------------------------------------------------------
| Same URL surface as the original path-based route file, now dispatched
| through controllers/services instead of inline closures.
*/
Route::prefix('v1')->group(function () {
// ── stream_sessions ─────────────────────────────────────────────────────
Route::get('/stream-sessions',                 [StreamSessionController::class, 'index']);
Route::get('/stream-sessions/{match}',     [StreamSessionController::class, 'show']);
Route::post('/stream-sessions',                [StreamSessionController::class, 'store']);
Route::put('/stream-sessions/{match}',     [StreamSessionController::class, 'update']);
Route::delete('/stream-sessions/{match}',  [StreamSessionController::class, 'destroy']);
// ── stream_events ────────────────────────────────────────────────────────
Route::get('/stream-events/{match}',     [StreamEventController::class, 'index']);
Route::post('/stream-events',                [StreamEventController::class, 'store']);
Route::delete('/stream-events/{id}',         [StreamEventController::class, 'destroy']);
// ── stream_views (media-server view-count tick) ────────────────────────────
Route::post('/stream-views',                 [MatchViewsController::class, 'storeFromStream']);
// ── stream_replay (media server posts the HLS URL when a match completes; X-Media-Key secret) ──
Route::post('/stream-replay',                [MatchReplayController::class, 'store']);
// ── broadcaster_rank ─────────────────────────────────────────────────────
Route::get('/broadcaster-rank/{broadcasterId}',               [BroadcasterRankController::class, 'show']);
Route::get('/broadcaster-rank/{broadcasterId}/highest-views', [BroadcasterRankController::class, 'highestViews']);
Route::post('/broadcaster-rank/{broadcasterId}/award',        [BroadcasterRankController::class, 'award']);
Route::put('/broadcaster-rank/{broadcasterId}',               [BroadcasterRankController::class, 'update']);
Route::delete('/broadcaster-rank/{broadcasterId}',            [BroadcasterRankController::class, 'destroy']);
});

// Facebook redirects the browser here after login; identity comes from the signed `state`.
Route::prefix('v1')->middleware(['rate.limit:30,1'])->group(function () {
    Route::get('facebook/callback', [FacebookConnectionController::class, 'callback']);
});
