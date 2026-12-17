<?php

namespace App\Services;

use App\Models\FeatureRestriction;
use App\Models\MatchAdRevenue;
use App\Models\MatchModel;
use App\Models\StreamSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Switch a platform feature off to stop misuse, for everyone, for one broadcaster, or for broadcasters that meet a
 * criterion. The only criterion today is "streams to": the match's stream session sends to YouTube, Facebook or a custom
 * RTMP address (stream_sessions.platform_targets).
 *
 * Adding a feature = adding it to FEATURES and checking restrictionFor() where the feature is used.
 */
class FeatureRestrictionService
{
    /** Platforms a "streams to" criterion can name. */
    public const PLATFORMS = ['youtube' => 'YouTube', 'facebook' => 'Facebook', 'rtmp_custom' => 'Other (custom RTMP)'];

    public const FEATURES = [
        'match_revenue' => [
            'label'       => 'Match ad revenue',
            'description' => 'The broadcaster earns no share of the ad revenue from their matches. Their share is withheld and shown to them with the reason.',
        ],
        'self_ads' => [
            'label'       => 'Own sponsor ads',
            'description' => 'The broadcaster cannot post their own sponsor ads on their matches.',
        ],
        // ── Billing pilots: test which way clubs prefer to pay. Switching one off only stops NEW purchases of it; what a club
        //    already bought keeps working. Broadcasters are not told (a pilot should not be nudged), and the note is internal.
        'billing_monthly' => [
            'label'       => 'Monthly plans',
            'description' => 'The broadcaster cannot buy or renew a monthly plan, so pay per match is their way to pay. A running subscription continues until it expires.',
            'group'       => 'billing', 'notify' => false,
        ],
        'billing_per_match' => [
            'label'       => 'Pay per match',
            'description' => 'The broadcaster cannot buy a match pass, so monthly plans are their way to pay. Passes already bought still work.',
            'group'       => 'billing', 'notify' => false,
        ],
    ];

    /** Who a restriction can be aimed at. 'broadcaster' (one person) is kept for older records; the page uses 'selected'. */
    public const SCOPES = ['all', 'broadcaster', 'selected', 'sample', 'criteria'];

    /** @var array<string, Collection<int, FeatureRestriction>> active restrictions, loaded once per feature per request */
    private array $active = [];

    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    /* ── Checking ───────────────────────────────────────────────── */

    /** The active restriction that applies, or null. Pass the match for a match-level feature, or just the user. */
    public function restrictionFor(string $feature, ?MatchModel $match = null, ?User $user = null): ?FeatureRestriction
    {
        $userId = $user?->id ?? $match?->author_id;

        foreach ($this->activeFor($feature) as $r) {
            $hit = match ($r->scope) {
                'all'         => true,
                'broadcaster' => $userId !== null && $r->user_id === $userId,
                'selected'    => $userId !== null && in_array($userId, (array) ($r->criteria['user_ids'] ?? []), true),
                'sample'      => $userId !== null && $this->inSample($userId, (array) $r->criteria),
                'criteria'    => $this->meetsCriteria((array) $r->criteria, $match, $userId),
                default       => false,
            };
            if ($hit) {
                return $r;
            }
        }

        return null;
    }

    /** Throws a friendly error when a user-level feature is switched off for them. */
    public function assertAllowed(string $feature, User $user, ?string $message = null): void
    {
        if ($r = $this->restrictionFor($feature, null, $user)) {
            $label = self::FEATURES[$feature]['label'] ?? 'This feature';
            throw ValidationException::withMessages(['feature' => [$message ?? "{$label} is switched off for your account. {$r->reason}"]]);
        }
    }

    /** Which ways of paying this broadcaster can use right now. */
    public function billingOptions(User $user): array
    {
        return [
            'monthly'   => $this->restrictionFor('billing_monthly', null, $user) === null,
            'per_match' => $this->restrictionFor('billing_per_match', null, $user) === null,
        ];
    }

    /** Deterministic A/B split: a broadcaster always lands in the same bucket (0-99), so a pilot group never changes. */
    public static function bucketOf(string $userId): int
    {
        return crc32($userId) % 100;
    }

    /** Group A is the first `percent`% of buckets, group B is the rest. */
    private function inSample(string $userId, array $criteria): bool
    {
        $percent = (int) ($criteria['percent'] ?? 0);
        $inA = self::bucketOf($userId) < $percent;

        return ($criteria['group'] ?? 'A') === 'B' ? ! $inA : $inA;
    }

    /** @return Collection<int, FeatureRestriction> */
    private function activeFor(string $feature): Collection
    {
        return $this->active[$feature] ??= FeatureRestriction::where('feature', $feature)->where('is_active', true)->get();
    }

    private function meetsCriteria(array $criteria, ?MatchModel $match, ?string $userId): bool
    {
        $wanted = array_map('strtolower', (array) ($criteria['streams_to'] ?? []));
        if ($wanted === []) {
            return false;
        }
        $platforms = $match ? $this->platformsForMatch($match->id) : ($userId ? $this->platformsForUser($userId) : []);

        return array_intersect($wanted, $platforms) !== [];
    }

    /** @return list<string> youtube | facebook | rtmp_custom */
    public function platformsForMatch(string $matchId): array
    {
        return $this->platformsFrom(StreamSession::where('match_id', $matchId)->pluck('platform_targets'));
    }

    /** What a broadcaster has streamed to recently (a user-level feature has no single match to look at). */
    public function platformsForUser(string $userId, int $days = 30): array
    {
        return $this->platformsFrom(StreamSession::where('broadcaster_id', $userId)->where('created_at', '>=', now()->subDays($days))->pluck('platform_targets'));
    }

    /** platform_targets may hold names ("youtube") or objects with a url; read both, and call anything else a custom RTMP. */
    private function platformsFrom(iterable $targetLists): array
    {
        $found = [];
        foreach ($targetLists as $targets) {
            foreach ((array) $targets as $t) {
                $text = strtolower(is_string($t) ? $t : json_encode($t));
                if ($text === '' || $text === 'null') {
                    continue;
                }
                $found[] = match (true) {
                    str_contains($text, 'youtube') || str_contains($text, 'youtu.be') => 'youtube',
                    str_contains($text, 'facebook') || str_contains($text, 'fb.com')  => 'facebook',
                    default                                                           => 'rtmp_custom',
                };
            }
        }

        return array_values(array_unique($found));
    }

    /* ── Who is affected (for the preview and the notice) ───────── */

    /** @return list<string> broadcaster ids */
    public function affectedBroadcasterIds(string $scope, ?string $userId, array $criteria): array
    {
        if ($scope === 'broadcaster') {
            return $userId ? [$userId] : [];
        }
        if ($scope === 'all') {
            return User::where('role', 'broadcaster')->where('status', 'active')->pluck('id')->all();
        }
        if ($scope === 'selected') {
            return array_values(array_unique((array) ($criteria['user_ids'] ?? [])));
        }
        if ($scope === 'sample') {
            return User::where('role', 'broadcaster')->where('status', 'active')->pluck('id')
                ->filter(fn ($id) => $this->inSample($id, $criteria))->values()->all();
        }

        $wanted = array_map('strtolower', (array) ($criteria['streams_to'] ?? []));
        $ids = [];
        StreamSession::whereNotNull('broadcaster_id')->where('created_at', '>=', now()->subDays(90))
            ->select('broadcaster_id', 'platform_targets')->get()
            ->each(function ($s) use ($wanted, &$ids) {
                if (array_intersect($wanted, $this->platformsFrom([$s->platform_targets])) !== []) {
                    $ids[$s->broadcaster_id] = true;
                }
            });

        return array_keys($ids);
    }

    /** What switching this off would touch right now. */
    public function preview(string $feature, string $scope, ?string $userId, array $criteria): array
    {
        $ids = $this->affectedBroadcasterIds($scope, $userId, $criteria);
        $out = ['broadcasters' => count($ids)];

        if (($f = self::FEATURES[$feature] ?? null) && ($f['group'] ?? null) === 'billing') {
            // Existing subscriptions keep running; and nobody may be left with no way to pay at all.
            $out['with_active_subscription'] = \App\Models\UserPlanSubscription::whereIn('user_id', $ids)->where('status', 'active')->distinct('user_id')->count('user_id');
            $out['without_payment_option'] = $this->leftWithoutOption($feature, $ids);
        }

        if ($feature === 'match_revenue') {
            $rows = MatchAdRevenue::whereIn('broadcaster_id', $ids)->where('broadcaster_amount', '>', 0);
            $out['matches_with_revenue'] = (clone $rows)->distinct('match_id')->count('match_id');
            $out['earnings_withheld'] = (int) $rows->sum('broadcaster_amount');
        }

        return $out;
    }

    /* ── Changing restrictions ──────────────────────────────────── */

    public function create(array $data, User $admin, ?Request $request = null): FeatureRestriction
    {
        $criteria = match ($data['scope']) {
            'criteria' => ['streams_to' => array_values($data['criteria']['streams_to'])],
            'selected' => ['user_ids' => array_values(array_unique($data['criteria']['user_ids']))],
            'sample'   => ['percent' => (int) $data['criteria']['percent'], 'group' => $data['criteria']['group'] ?? 'A'],
            default    => null,
        };
        if ((self::FEATURES[$data['feature']]['group'] ?? null) === 'billing') {
            $ids = $this->affectedBroadcasterIds($data['scope'], $data['user_id'] ?? null, (array) $criteria);
            $stuck = $this->leftWithoutOption($data['feature'], $ids);
            if ($stuck > 0) {
                throw ValidationException::withMessages(['feature' => ["{$stuck} broadcaster" . ($stuck === 1 ? '' : 's') . ' would be left with no way to pay. Keep one billing option on for everyone.']]);
            }
        }

        $r = FeatureRestriction::create([
            'feature'    => $data['feature'],
            'scope'      => $data['scope'],
            'user_id'    => $data['scope'] === 'broadcaster' ? $data['user_id'] : null,
            'criteria'   => $criteria,
            'reason'     => $data['reason'],
            'is_active'  => true,
            'created_by' => $admin->id,
        ]);
        unset($this->active[$r->feature]);

        $this->audit->log('admin_feature_restricted', 'restrictions', 'Admin switched off ' . self::FEATURES[$r->feature]['label'] . " ({$r->scope})",
            ['restriction_id' => $r->id, 'feature' => $r->feature, 'scope' => $r->scope, 'user_id' => $r->user_id, 'criteria' => $r->criteria, 'reason' => $r->reason], $r, $request);

        $this->tell($r, true);
        $this->reapply($r);

        return $r;
    }

    public function lift(FeatureRestriction $r, User $admin, string $note, ?Request $request = null): FeatureRestriction
    {
        if (! $r->is_active) {
            throw ValidationException::withMessages(['restriction' => ['This restriction is already lifted.']]);
        }
        $r->forceFill(['is_active' => false, 'lifted_by' => $admin->id, 'lifted_at' => now(), 'lift_note' => $note])->save();
        unset($this->active[$r->feature]);

        $this->audit->log('admin_feature_restriction_lifted', 'restrictions', 'Admin switched ' . self::FEATURES[$r->feature]['label'] . ' back on',
            ['restriction_id' => $r->id, 'note' => $note], $r, $request);

        $this->tell($r, false);
        $this->reapply($r);

        return $r;
    }

    /** Revenue already worked out for matches is recalculated, so a new restriction (or a lifted one) shows at once. */
    private function reapply(FeatureRestriction $r): void
    {
        if ($r->feature !== 'match_revenue') {
            return;
        }
        $revenue = app(MatchRevenueService::class);       // resolved here: it depends on this service too
        $ids = MatchAdRevenue::query()
            ->when($r->scope === 'broadcaster', fn ($q) => $q->where('broadcaster_id', $r->user_id))
            ->distinct()->pluck('match_id');

        MatchModel::whereIn('id', $ids)->chunkById(100, fn ($matches) => $matches->each(fn ($m) => $revenue->recomputeForMatch($m)));
    }

    private function tell(FeatureRestriction $r, bool $on): void
    {
        if (self::FEATURES[$r->feature]['notify'] ?? true) {
            $this->tellBroadcasters($r, $on);
        }
    }

    private function tellBroadcasters(FeatureRestriction $r, bool $on): void
    {
        $label = self::FEATURES[$r->feature]['label'];
        $users = User::whereIn('id', $this->affectedBroadcasterIds($r->scope, $r->user_id, (array) $r->criteria))->get();

        $users->chunk(200)->each(fn ($chunk) => $this->notifications->notifyUsers($chunk, $on ? [
            'type' => 'feature.restricted', 'kind' => 'alert', 'title' => "{$label} was switched off",
            'message' => "{$label} is switched off for your account. Reason: {$r->reason}", 'email' => true,
        ] : [
            'type' => 'feature.restored', 'kind' => 'success', 'title' => "{$label} is back on",
            'message' => "{$label} is switched back on for your account.",
        ]));
    }

    /* ── Billing pilots ─────────────────────────────────────────── */

    /**
     * How many of these broadcasters would have NO way to pay if `$feature` were switched off for them: the other billing
     * option must still be available. Checked per broadcaster against the restrictions already active.
     */
    private function leftWithoutOption(string $feature, array $ids): int
    {
        $other = $feature === 'billing_monthly' ? 'billing_per_match' : 'billing_monthly';
        if ($this->activeFor($other)->isEmpty()) {
            return 0;
        }
        $n = 0;
        foreach (User::whereIn('id', $ids)->get() as $u) {
            if ($this->restrictionFor($other, null, $u) !== null) {
                $n++;
            }
        }

        return $n;
    }

    /** What the group did since a billing restriction began: monthly plans bought vs match passes bought. */
    public function pilotStats(FeatureRestriction $r): ?array
    {
        if ((self::FEATURES[$r->feature]['group'] ?? null) !== 'billing' || ! $r->is_active) {
            return null;
        }
        $ids = $this->affectedBroadcasterIds($r->scope, $r->user_id, (array) $r->criteria);

        $monthly = \Illuminate\Support\Facades\DB::table('user_plan_subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')
            ->whereIn('s.user_id', $ids)->where('s.created_at', '>=', $r->created_at)->where('p.price', '>', 0)->whereIn('s.status', ['active', 'expired', 'cancelled'])
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(p.price), 0) AS kes, COUNT(DISTINCT s.user_id) AS buyers')->first();
        $passes = \App\Models\MatchPass::whereIn('user_id', $ids)->where('status', 'active')->where('created_at', '>=', $r->created_at)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS kes, COUNT(DISTINCT user_id) AS buyers')->first();

        return [
            'broadcasters' => count($ids),
            'since'        => optional($r->created_at)->toIso8601String(),
            'monthly'      => ['purchases' => (int) $monthly->n, 'kes' => (int) $monthly->kes, 'buyers' => (int) $monthly->buyers],
            'per_match'    => ['purchases' => (int) $passes->n, 'kes' => (int) $passes->kes, 'buyers' => (int) $passes->buyers],
        ];
    }
}
