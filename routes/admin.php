<?php

use App\Http\Controllers\Api\V1\Admin\AdminAccountController;
use App\Http\Controllers\Api\V1\Admin\AdminAdvertisementController;
use App\Http\Controllers\Api\V1\Admin\AdminAnalyticsController;
use App\Http\Controllers\Api\V1\Admin\AdminClubController;
use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminLeagueController;
use App\Http\Controllers\Api\V1\Admin\AdminMatchController;
use App\Http\Controllers\Api\V1\Admin\AdminFeatureRestrictionController;
use App\Http\Controllers\Api\V1\Admin\AdminOwnershipController;
use App\Http\Controllers\Api\V1\Admin\AdminNotificationController;
use App\Http\Controllers\Api\V1\Admin\AdminPlanController;
use App\Http\Controllers\Api\V1\Admin\AdminPlayerController;
use App\Http\Controllers\Api\V1\Admin\AdminRefereeController;
use App\Http\Controllers\Api\V1\Admin\AdminSystemController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\Admin\AdminAdvertiserVettingController;
use App\Http\Controllers\Api\V1\MatchBidController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin API  (/api/v1/admin/…)
|--------------------------------------------------------------------------
| Roles (strict):
|   superadmin     everything + manages other admins
|   admin_finance  subscriptions, plans, advertisements, payments, revenue, advertiser vetting
|   admin_content  matches, clubs, leagues, players, referees
| Several admins may share the same role. `admin:<scope>` lets superadmin through too.
*/
Route::prefix('v1/admin')
    ->middleware(['auth:sanctum', 'active.user', 'admin', 'rate.limit:30,1'])
    ->group(function () {

        // ── Dashboard (any admin) ──────────────────────────────────────────
        Route::get('dashboard', [AdminAnalyticsController::class, 'dashboard']);

        Route::middleware('admin:finance')->group(function () {
            Route::get ('payouts', [\App\Http\Controllers\Api\V1\PayoutController::class, 'index']);
            Route::post('payouts/{kind}/{id}', [\App\Http\Controllers\Api\V1\PayoutController::class, 'advance'])->whereIn('kind', ['match', 'league']);
        });
        Route::post('legal-documents', [\App\Http\Controllers\Api\V1\LegalDocumentController::class, 'store'])->middleware('admin:super');

        // ── Analytics ──────────────────────────────────────────────────────
        Route::prefix('analytics')->group(function () {
            Route::get('user-growth', [AdminAnalyticsController::class, 'userGrowth']);
            // Match and device analytics are content data: finance admins don't see them.
            Route::middleware('admin:content')->group(function () {
                Route::get('matches', [AdminAnalyticsController::class, 'matchAnalytics']);
                Route::get('devices', [AdminAnalyticsController::class, 'deviceAnalytics']);
            });
            Route::middleware('admin:finance')->group(function () {

                Route::get('revenue', [AdminAnalyticsController::class, 'revenue']);
                Route::get('ads',     [AdminAnalyticsController::class, 'adPerformance']);
            });
            Route::middleware('admin:super')->group(function () {
                Route::get('audit-logs', [AdminAnalyticsController::class, 'auditLogs']);
                Route::get('logs',       [AdminAnalyticsController::class, 'logAnalytics']);
            });
        });

        // ── Admin accounts (superadmin only) ───────────────────────────────
        Route::middleware('admin:super')->prefix('admins')->group(function () {
            Route::get   ('',                [AdminAccountController::class, 'index']);
            Route::get   ('roles',           [AdminAccountController::class, 'roles']);
            Route::post  ('',                [AdminAccountController::class, 'store']);
            Route::put   ('{admin}',         [AdminAccountController::class, 'update']);
            Route::post  ('{admin}/suspend', [AdminAccountController::class, 'suspend']);
            Route::post  ('{admin}/activate',[AdminAccountController::class, 'activate']);
            Route::post  ('{admin}/reset-password', [AdminAccountController::class, 'resetPassword']);
            Route::delete('{admin}',         [AdminAccountController::class, 'destroy']);
        });

        // ── Users (any admin reads / moderates; destructive bits are super only) ──
        Route::prefix('users')->group(function () {
            Route::get   ('',                     [AdminUserController::class, 'index']);
            Route::get   ('{user}',               [AdminUserController::class, 'show']);
            Route::put   ('{user}',               [AdminUserController::class, 'update']);
            Route::delete('{user}',               [AdminUserController::class, 'destroy']);
            Route::post  ('{id}/restore',         [AdminUserController::class, 'restore']);
            Route::post  ('{user}/suspend',       [AdminUserController::class, 'suspend']);
            Route::post  ('{user}/activate',      [AdminUserController::class, 'activate']);
            Route::get   ('{user}/login-history', [AdminUserController::class, 'loginHistory']);
            Route::middleware('admin:super')->group(function () {
                Route::delete('{id}/force',          [AdminUserController::class, 'forceDestroy']);
                Route::post  ('{user}/impersonate',  [AdminUserController::class, 'impersonate']);
            });
            Route::middleware('admin:finance')->post('{user}/subscriptions/grant', [AdminPlanController::class, 'grant']);
        });

        // ══ FINANCE: plans, subscriptions, ads, payments, advertiser vetting ═══
        Route::middleware('admin:finance')->group(function () {

            // Finance overview + bids list (frontend: /admin/finance/dashboard, /admin/bids)
            Route::get('finance/dashboard', [AdminDashboardController::class, 'finance']);
            Route::get('bids',              [AdminDashboardController::class, 'bids']);

            // Switch platform features off to stop misuse (all broadcasters, one, or by criteria such as streaming to YouTube/Facebook)
            Route::prefix('restrictions')->group(function () {
                Route::get ('options',              [AdminFeatureRestrictionController::class, 'options']);
                Route::get ('',                     [AdminFeatureRestrictionController::class, 'index']);
                Route::post('preview',              [AdminFeatureRestrictionController::class, 'preview']);
                Route::post('',                     [AdminFeatureRestrictionController::class, 'store']);
                Route::post('{restriction}/lift',   [AdminFeatureRestrictionController::class, 'lift']);
            });

            Route::prefix('plans')->group(function () {
                Route::get   ('',              [AdminPlanController::class, 'index']);
                Route::get   ('deleted',       [AdminPlanController::class, 'deleted']);
                Route::post  ('',              [AdminPlanController::class, 'store']);
                Route::put   ('{plan}',        [AdminPlanController::class, 'update']);
                Route::post  ('{plan}/toggle', [AdminPlanController::class, 'toggle']);
                Route::delete('{plan}',        [AdminPlanController::class, 'destroy']);
                Route::post  ('{id}/restore',  [AdminPlanController::class, 'restore']);
                Route::delete('{id}/force',    [AdminPlanController::class, 'forceDestroy']);
            });

            Route::prefix('subscriptions')->group(function () {
                Route::get   ('',                      [AdminPlanController::class, 'subscriptions']);
                Route::delete('{subscription}/revoke', [AdminPlanController::class, 'revoke']);
                Route::post  ('{subscription}/extend', [AdminPlanController::class, 'extend']);
            });

            Route::prefix('advertisements')->group(function () {
                Route::get   ('',                          [AdminAdvertisementController::class, 'index']);
                Route::put   ('{advertisement}',           [AdminAdvertisementController::class, 'update']);
                Route::patch ('{advertisement}/status',    [AdminAdvertisementController::class, 'setStatus']);
                Route::delete('{advertisement}',           [AdminAdvertisementController::class, 'destroy']);
                Route::post  ('{id}/restore',              [AdminAdvertisementController::class, 'restore']);
                Route::delete('{id}/force',                [AdminAdvertisementController::class, 'forceDestroy']);
                Route::get   ('{advertisement}/analytics', [AdminAdvertisementController::class, 'analytics']);
            });

            // Advertiser vetting (league-sponsor bids need an approved advertiser)
            Route::prefix('advertisers')->group(function () {
                Route::get ('',                     [AdminAdvertiserVettingController::class, 'index']);
                Route::get ('{user}',               [AdminAdvertiserVettingController::class, 'show']);
                Route::post('{user}/approve',       [AdminAdvertiserVettingController::class, 'approve']);
                Route::post('{user}/reject',        [AdminAdvertiserVettingController::class, 'reject']);
                Route::post('{user}/violation',     [AdminAdvertiserVettingController::class, 'violation']);
                Route::post('{user}/approve-league',[AdminAdvertiserVettingController::class, 'approveLeague']);
                Route::post('{user}/revoke-league', [AdminAdvertiserVettingController::class, 'revokeLeague']);
                Route::post('{user}/verify-license',[AdminAdvertiserVettingController::class, 'verifyLicense']);
            });

            Route::post('match-bids/resolve', [MatchBidController::class, 'resolve']);

            Route::prefix('payments')->group(function () {
                Route::get ('',                  [AdminAdvertisementController::class, 'payments']);
                Route::get ('revenue',           [AdminAdvertisementController::class, 'revenue']);
                Route::post('{payment}/verify',  [AdminAdvertisementController::class, 'verifyPayment']);
                Route::get ('{payment}/verifications/{verification}', [AdminAdvertisementController::class, 'verification']);
                Route::post('{payment}/confirm', [AdminAdvertisementController::class, 'confirmPayment']);
                Route::post('{payment}/refund',  [AdminAdvertisementController::class, 'refundPayment']);
            });
        });

        // ══ CONTENT: matches, clubs, players, referees, leagues ═══════════════
        Route::middleware('admin:content')->group(function () {

            Route::get('content/dashboard', [AdminDashboardController::class, 'content']);

            Route::prefix('matches')->group(function () {
                Route::get   ('',                 [AdminMatchController::class, 'index']);
                Route::delete('{match}',          [AdminMatchController::class, 'destroy']);
                Route::post  ('{id}/restore',     [AdminMatchController::class, 'restore']);
                Route::delete('{match}/force',    [AdminMatchController::class, 'forceDestroy']);
                Route::patch ('{match}/reassign', [AdminMatchController::class, 'reassign']);
                Route::patch ('{match}/transfer-ownership', [AdminOwnershipController::class, 'match']);
                Route::post  ('{match}/flag',     [AdminMatchController::class, 'flag']);          // misconduct: no ad revenue for the broadcaster
                Route::delete('{match}/flag',     [AdminMatchController::class, 'clearFlag']);
            });

            Route::prefix('clubs')->group(function () {
                Route::get   ('',             [AdminClubController::class, 'index']);
                Route::post  ('',             [AdminClubController::class, 'store']);
                Route::put   ('{club}',       [AdminClubController::class, 'update']);
                Route::delete('{club}',       [AdminClubController::class, 'destroy']);
                Route::post  ('{id}/restore', [AdminClubController::class, 'restore']);
                Route::delete('{id}/force',   [AdminClubController::class, 'forceDestroy']);
                Route::patch ('{club}/transfer-ownership', [AdminOwnershipController::class, 'club']);
            });

            Route::prefix('players')->group(function () {
                Route::get   ('',             [AdminPlayerController::class, 'index']);
                Route::post  ('',             [AdminPlayerController::class, 'store']);
                Route::put   ('{player}',     [AdminPlayerController::class, 'update']);
                Route::delete('{player}',     [AdminPlayerController::class, 'destroy']);
                Route::post  ('{id}/restore', [AdminPlayerController::class, 'restore']);
                Route::delete('{id}/force',   [AdminPlayerController::class, 'forceDestroy']);
            });

            Route::prefix('referees')->group(function () {
                Route::get   ('',             [AdminRefereeController::class, 'index']);
                Route::post  ('',             [AdminRefereeController::class, 'store']);
                Route::put   ('{referee}',    [AdminRefereeController::class, 'update']);
                Route::delete('{referee}',    [AdminRefereeController::class, 'destroy']);
                Route::post  ('{id}/restore', [AdminRefereeController::class, 'restore']);
                Route::delete('{id}/force',   [AdminRefereeController::class, 'forceDestroy']);
            });

            Route::prefix('leagues')->group(function () {
                Route::get   ('',             [AdminLeagueController::class, 'index']);
                Route::post  ('',             [AdminLeagueController::class, 'store']);
                Route::put   ('{league}',     [AdminLeagueController::class, 'update']);
                Route::delete('{league}',     [AdminLeagueController::class, 'destroy']);
                Route::post  ('{id}/restore', [AdminLeagueController::class, 'restore']);
                Route::delete('{id}/force',   [AdminLeagueController::class, 'forceDestroy']);
                Route::patch ('{league}/transfer-ownership', [AdminOwnershipController::class, 'league']);
            });
        });

        // ══ SUPER ADMIN: notifications broadcast + system ═════════════════════
        Route::middleware('admin:super')->group(function () {
            Route::post('notifications/broadcast', [AdminNotificationController::class, 'broadcast']);

            Route::prefix('system')->group(function () {
                Route::get   ('health',                 [AdminSystemController::class, 'health']);
                Route::post  ('cache/clear',            [AdminSystemController::class, 'clearCache']);
                Route::post  ('cache/clear-key',        [AdminSystemController::class, 'clearCacheKey']);
                Route::get   ('failed-jobs',            [AdminSystemController::class, 'failedJobs']);
                Route::post  ('failed-jobs/{id}/retry', [AdminSystemController::class, 'retryJob']);
                Route::delete('failed-jobs/{id}',       [AdminSystemController::class, 'deleteJob']);
                Route::delete('failed-jobs',            [AdminSystemController::class, 'flushFailedJobs']);
            });
        });
    });
