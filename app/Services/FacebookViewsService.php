<?php

namespace App\Services;

use App\Models\FacebookConnection;
use App\Models\MatchViews;
use App\Models\StreamSession;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Facebook Page connection (OAuth) and live-view polling.
 *
 * Fans watch on the club's Facebook Page, so concurrent viewers come from the Graph API
 * (/{page-id}/live_videos -> live_views) and are stored in match_views as platform=facebook,
 * metric=concurrent. When the match ends, total_views is read once and stored as metric=total.
 */
class FacebookViewsService
{
    private const OAUTH_ERROR_CODES = [190, 102, 10, 200]; // token expired/revoked or permission lost

    public function __construct(private FeatureRestrictionService $restrictions, private MatchMinuteResolver $minutes)
    {
    }

    /* ── Connect flow ───────────────────────────────────────────── */

    public function loginUrl(User $user): string
    {
        $state = Crypt::encryptString(json_encode(['uid' => $user->id, 'exp' => now()->addMinutes(15)->timestamp]));

        return 'https://www.facebook.com/' . $this->version() . '/dialog/oauth?' . http_build_query([
            'client_id'    => config('services.facebook.app_id'),
            'redirect_uri' => config('services.facebook.redirect_uri'),
            'state'        => $state,
            'scope'        => config('services.facebook.scopes'),
        ]);
    }

    /** @return int number of Pages connected */
    public function handleCallback(string $code, string $state): int
    {
        $payload = json_decode(Crypt::decryptString($state), true);
        if (! $payload || ($payload['exp'] ?? 0) < now()->timestamp) {
            throw new \RuntimeException('The Facebook connection link expired. Please try again.');
        }
        $userId = $payload['uid'];
        if (! User::whereKey($userId)->exists()) {
            throw new \RuntimeException('Account not found.');
        }

        $short = $this->http()->get($this->url('oauth/access_token'), [
            'client_id'     => config('services.facebook.app_id'),
            'client_secret' => config('services.facebook.app_secret'),
            'redirect_uri'  => config('services.facebook.redirect_uri'),
            'code'          => $code,
        ])->throw()->json('access_token');

        // Page tokens taken from a long-lived user token do not expire.
        $long = $this->http()->get($this->url('oauth/access_token'), [
            'grant_type'        => 'fb_exchange_token',
            'client_id'         => config('services.facebook.app_id'),
            'client_secret'     => config('services.facebook.app_secret'),
            'fb_exchange_token' => $short,
        ])->throw()->json('access_token');

        $pages = $this->http()->get($this->url('me/accounts'), [
            'fields'       => 'id,name,access_token',
            'limit'        => 100,
            'access_token' => $long,
        ])->throw()->json('data', []);

        foreach ($pages as $page) {
            FacebookConnection::withTrashed()->updateOrCreate(
                ['user_id' => $userId, 'page_id' => $page['id']],
                [
                    'page_name'         => $page['name'] ?? null,
                    'page_access_token' => $page['access_token'],
                    'status'            => 'active',
                    'last_error'        => null,
                    'deleted_at'        => null,
                ],
            );
        }

        return count($pages);
    }

    /* ── Polling ────────────────────────────────────────────────── */

    /** Poll every live match that streams to Facebook. @return int samples stored */
    public function pollLiveMatches(): int
    {
        $stored = 0;

        StreamSession::where('status', 'live')->whereNotNull('match_id')->get()
            ->each(function (StreamSession $s) use (&$stored) {
                if (! in_array('facebook', $this->restrictions->platformsForMatch($s->match_id), true)) {
                    return;
                }
                $stored += $this->pollMatch($s->match_id, $s->broadcaster_id);
            });

        return $stored;
    }

    public function pollMatch(string $matchId, ?string $broadcasterId): int
    {
        $stored = 0;
        $minute = $this->minutes->forMatch($matchId);
        foreach ($this->connections($broadcasterId) as $conn) {
            $live = $this->findLiveVideo($conn);
            if (! $live) {
                continue;
            }
            MatchViews::create([
                'match_id'   => $matchId,
                'platform'   => 'facebook',
                'metric'     => 'concurrent',
                'minute'     => $minute,
                'source_id'  => $live['id'],
                'view_count' => (int) ($live['live_views'] ?? 0),
                'created_at' => now(),
            ]);
            // Total views so far (may be absent while live); kept as its own metric, never added to concurrent.
            if (isset($live['total_views'])) {
                MatchViews::create([
                    'match_id'   => $matchId,
                    'platform'   => 'facebook',
                    'metric'     => 'total',
                    'minute'     => $minute,
                    'source_id'  => $live['id'],
                    'view_count' => (int) $live['total_views'],
                    'created_at' => now(),
                ]);
            }
            $stored++;
        }

        return $stored;
    }

    /** After a match ends, read total_views once for any Facebook video we sampled. @return int totals stored */
    public function finalizeEnded(): int
    {
        $stored = 0;

        $ended = StreamSession::where('status', '!=', 'live')->whereNotNull('match_id')
            ->where('updated_at', '>=', now()->subHours(6))->get();

        foreach ($ended as $s) {
            $sample = MatchViews::where('match_id', $s->match_id)->where('platform', 'facebook')
                ->where('metric', 'concurrent')->whereNotNull('source_id')->latest('created_at')->first();
            // Skip if a final total was already read after the session ended.
            $already = MatchViews::where('match_id', $s->match_id)->where('platform', 'facebook')->where('metric', 'total')
                ->where('created_at', '>=', $s->updated_at)->exists();
            if (! $sample || $already) {
                continue;
            }

            foreach ($this->connections($s->broadcaster_id) as $conn) {
                $res = $this->http()->get($this->url($sample->source_id), [
                    'fields'       => 'id,status,total_views',
                    'access_token' => $conn->page_access_token,
                ]);
                if ($res->successful() && $res->json('total_views') !== null) {
                    MatchViews::create([
                        'match_id'   => $s->match_id,
                        'platform'   => 'facebook',
                        'metric'     => 'total',
                        'source_id'  => $sample->source_id,
                        'view_count' => (int) $res->json('total_views'),
                        'created_at' => now(),
                    ]);
                    $stored++;
                    break;
                }
            }
        }

        return $stored;
    }

    /* ── Internals ──────────────────────────────────────────────── */

    /**
     * The broadcaster's connected Pages. Only a Page that is actually LIVE yields a sample, so a contractor with
     * Pages for several clubs is polled across all of them.
     */
    private function connections(?string $userId)
    {
        return $userId
            ? FacebookConnection::where('user_id', $userId)->where('status', 'active')->get()
            : collect();
    }

    /** The Page's current LIVE broadcast, or null. */
    private function findLiveVideo(FacebookConnection $conn): ?array
    {
        $res = $this->http()->get($this->url("{$conn->page_id}/live_videos"), [
            'fields'       => 'id,status,live_views,total_views,creation_time',
            'limit'        => 5,
            'access_token' => $conn->page_access_token,
        ]);

        $conn->forceFill(['last_polled_at' => now()])->save();

        if ($res->failed()) {
            $code = (int) $res->json('error.code');
            $conn->forceFill([
                'status'     => in_array($code, self::OAUTH_ERROR_CODES, true) ? 'revoked' : $conn->status,
                'last_error' => substr((string) $res->json('error.message', 'Facebook request failed'), 0, 250),
            ])->save();
            Log::warning('Facebook live poll failed', ['page' => $conn->page_id, 'code' => $code]);

            return null;
        }

        foreach ($res->json('data', []) as $video) {
            if (($video['status'] ?? null) === 'LIVE') {
                return $video;
            }
        }

        return null;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(10)->retry(2, 300, throw: false);
    }

    private function version(): string
    {
        return config('services.facebook.graph_version');
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . $this->version() . '/' . ltrim($path, '/');
    }
}
