<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\MakesSeedPayments;
use Database\Seeders\Concerns\PicksSeedUsers;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ads, owned by the kind of user who could really have made them:
 *
 *   advertiser campaigns  -> an advertiser whose declared category matches the ad (a betting ad is only
 *                            ever owned by the betting advertiser, never by a telecom or retail one)
 *   broadcaster self ads  -> only Pro subscribers, played on their own matches only (broadcaster_id = owner)
 *   donation banners      -> any broadcaster (free, every plan)
 *
 * Sizes follow the real rules: video 1920x1080, side image 640x1080 (1/3 screen), banner 800x600 (4:3).
 */
class AdvertisementSeeder extends Seeder
{
    use PicksSeedUsers, MakesSeedPayments;

    private const SIZE = ['video' => [1920, 1080], 'image' => [640, 1080], 'banner' => [800, 600]];

    public function run(): void
    {
        // category => [title, format, periods, status, tags]
        $catalogue = [
            'betting' => [
                ['Betika Halftime Promo',            'video',  ['halftime'],     'active',  ['football', 'betting']],
                ['SportPesa Pre-Match Hype',         'video',  ['before_match'], 'active',  ['football', 'betting']],
                ['Mozzart Bet Live Odds Flash',      'video',  ['halftime'],     'active',  ['live', 'betting']],
                ['1xBet Post-Match Recap Sponsor',   'video',  ['fulltime'],     'active',  ['betting']],
                ['SportPesa Pre-Match Sidebar',      'image',  ['before_match', 'first_half'], 'active', ['betting']],
                ['Betika Jackpot Sidebar',           'image',  ['first_half', 'second_half'], 'active', ['betting', 'jackpot']],
            ],
            'fmcg'    => [['Red Bull Energy Break',  'video',  ['halftime'],     'active',  ['energy', 'drink']]],
            'retail'  => [
                ['Nike Football Boots Launch',       'video',  ['before_match'], 'pending', ['sport', 'shoes']],
                ['Puma Match Day Collection',        'image',  ['halftime', 'second_half'], 'active', ['sport', 'apparel']],
                ['Adidas Predator Spotlight',        'image',  ['fulltime'],     'paused',  ['sport', 'shoes']],
            ],
            'telecom' => [['Safaricom Data Bundle Promo', 'image', ['before_match'], 'active', ['data', 'mobile']]],
            'alcohol' => [['Tusker Lager Match Celebration', 'image', ['fulltime'], 'active', ['beer', 'celebration']]],
        ];

        $profiles = DB::table('advertiser_profiles')->where('vetting_status', 'approved')->get()->groupBy('category');   // only vetted advertisers
        $rows = [];

        foreach ($catalogue as $category => $ads) {
            $owners = ($profiles[$category] ?? collect())->pluck('user_id')->all();
            if (! $owners) {
                continue;   // nobody registered to advertise this topic, so nobody can own the ad
            }

            foreach ($ads as [$title, $format, $periods, $status, $tags]) {
                $userId = $this->oneOf($owners);
                // Priced per format and slot (video costs more than an image), times the matches bought.
                $matchCount = random_int(3, 10);
                $price = $matchCount * array_sum(array_map(fn ($p) => (int) config("ads.general_slot_prices.{$format}.{$p}", 0), $periods));
                $paymentId = $this->makePayment($userId, $price, 'advertisement', $status === 'pending' ? 'pending' : 'completed');
                $row = $this->ad($userId, null, 'general', $title, $format, $periods, $status, $tags, $price, $paymentId, $category);
                $row['match_count'] = $matchCount;
                $rows[] = $row;
            }
        }

        // ── Broadcaster self ads: Pro plan only ───────────────────────────────
        $proBroadcasters = DB::table('user_plan_subscriptions as s')
            ->join('plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.status', 'active')->where('p.ads_enabled', true)
            ->pluck('s.user_id')->unique()->all();

        foreach ($proBroadcasters as $userId) {
            foreach (range(1, random_int(2, 3)) as $n) {
                $format  = $this->oneOf(['image', 'image', 'video']);
                // Video only runs in the three breaks; images may also run during either half.
                $pool    = $format === 'video' ? ['before_match', 'halftime', 'fulltime'] : ['before_match', 'first_half', 'halftime', 'second_half', 'fulltime'];
                $periods = collect($pool)->shuffle()->take(random_int(1, 3))->values()->all();
                $rows[] = $this->ad($userId, $userId, 'self', "My club promo #{$n}", $format, $periods, 'active', ['club'], 0, null, null);
            }
        }

        // ── Donation banners: free for every broadcaster ──────────────────────
        foreach ($this->userIds('broadcaster') as $userId) {
            $kind = $this->oneOf(['till', 'paybill', 'send_money']);
            $row  = $this->ad($userId, $userId, 'self', 'Support our club', 'banner', ['before_match', 'halftime', 'fulltime'], 'active', ['donation'], 0, null, null);
            $row['banner_type']    = 'donation';
            $row['banner_details'] = json_encode([
                'kind' => $kind, 'number' => (string) random_int(100000, 999999),
                'account' => $kind === 'paybill' ? 'CLUB' . random_int(10, 99) : null,
                'account_name' => 'CLUB SUPPORTERS', 'tagline' => 'Every shilling helps',
            ]);
            $rows[] = $row;
        }

        DB::table('advertisements')->insert($rows);
    }

    private function ad(string $userId, ?string $broadcasterId, string $campaign, string $title, string $format, array $periods, string $status, array $tags, int $price, ?string $paymentId, ?string $category): array
    {
        [$w, $h] = self::SIZE[$format];

        return [
            'id'               => (string) Str::uuid(),
            'user_id'          => $userId,
            'campaign_type'    => $campaign,
            'broadcaster_id'   => $broadcasterId,
            'payment_id'       => $paymentId,
            'slug'             => Str::slug($title) . '-' . Str::lower(Str::random(5)),
            'title'            => $title,
            'file_type'        => $format === 'video' ? 'video' : 'image',
            'ad_format'        => $format,
            'width'            => $w,
            'height'           => $h,
            'file_path'        => 'ads/' . Str::slug($title) . ($format === 'video' ? '.mp4' : '.png'),
            'duration'         => $format === 'video' ? random_int(10, 30) : 10,
            'price'            => $price,
            'periods'          => json_encode($periods),
            'match_count'      => $campaign === 'general' ? random_int(3, 10) : null,
            'end_date'         => now()->addMonths(random_int(3, 12))->toDateString(),
            'status'           => $status,
            'target_tags'      => json_encode($tags),
            'content_category' => $category,
            'banner_type'      => null,
            'banner_details'   => null,
            'created_at'       => now()->subDays(random_int(0, 20)),
            'updated_at'       => now(),
        ];
    }
}
