<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Plans carry exactly four capabilities: ads_enabled, analytics_enabled, max_cameras, max_matches.
 *
 *   Standard   ads_enabled = false → cannot post self-sponsorship ads, donation banners only
 *   Pro        ads_enabled = true  → self-sponsorship ads (10 free per month, KES 50 each after)
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name'              => 'Standard',
                'slug'              => 'standard',
                'description'       => 'Full broadcast pipeline for growing clubs and broadcasters. Donation banners only; no self-sponsorship ads.',
                'price'             => 1025,
                'match_price'       => 250,
                'duration_days'     => 30,
                'max_matches'       => 15,
                'max_cameras'       => 4,
                'quality'           => [480, 720, 1080, 1440, 2160],
                'ads_enabled'       => false,
                'analytics_enabled' => true,
                'is_active'         => true,
                'most_popular'      => true,
            ],
            [
                'name'              => 'Pro',
                'slug'              => 'pro',
                'description'       => 'More matches and cameras, plus self-sponsorship ads on your own matches.',
                'price'             => 2025,
                'match_price'       => 500,
                'duration_days'     => 30,
                'max_matches'       => 30,
                'max_cameras'       => 12,
                'quality'           => [480, 720, 1080, 1440, 2160],
                'ads_enabled'       => true,
                'analytics_enabled' => true,
                'is_active'         => true,
                'most_popular'      => false,
            ],
        ];

        foreach ($plans as $plan) {
            // updateOrCreate so re-seeding an existing database corrects ads_enabled.
            Plan::updateOrCreate(['slug' => $plan['slug']], array_merge(['id' => (string) Str::uuid()], $plan));
        }

        $this->command->info('Plans seeded: Standard, Pro');
    }
}
