<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\User;
use Spatie\Permission\Models\Role;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Create roles
        $roles = [
            'superadmin',
            'broadcaster',
            'advertiser',
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate([
                'name' => $role,
                'guard_name' => 'api', // change to 'web' if using web guard
            ]);
        }

        // More people so "random author" actually varies: broadcasters own football data,
        // advertisers own campaigns, and the two scoped admins show the strict admin roles.
        $extra = [
            ['Faith Mwangi',  'faith.mwangi@gmail.com',  '+254755000006', 'broadcaster'],
            ['Peter Otieno',  'peter.otieno@gmail.com',  '+254766000007', 'broadcaster'],
            ['Lucy Wambui',   'lucy.wambui@gmail.com',   '+254777000008', 'broadcaster'],
            ['Brian Kiprop',  'brian.kiprop@gmail.com',  '+254788000009', 'broadcaster'],
            ['Kevin Mutua',   'kevin.mutua@gmail.com',   '+254799000010', 'advertiser'],
            ['Sarah Njeri',   'sarah.njeri@gmail.com',   '+254700000011', 'advertiser'],
            ['Tom Barasa',    'tom.barasa@gmail.com',    '+254711000012', 'advertiser'],
            ['Finance Admin', 'finance@dimbacast.com',     '+254722000013', 'admin_finance'],
            ['Content Admin', 'content@dimbacast.com',     '+254733000014', 'admin_content'],
        ];

        $users = [
            [
                'id'                => (string) Str::uuid(),
                'name'              => 'John Kamau',
                'email'             => 'john.kamau@gmail.com',
                'phone'             => '+254711000002',
                'password'          => Hash::make('00000000'),
                'email_verified_at' => now(),
                'role'              => 'broadcaster',
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'rank'              => 1.0,
                'game_type'         => 'football',
            ],
            [
                'id'                => (string) Str::uuid(),
                'name'              => 'Mary Wanjiku',
                'email'             => 'mary.wanjiku@gmail.com',
                'phone'             => '+254722000003',
                'password'          => Hash::make('00000000'),
                'email_verified_at' => now(),
                'role'              => 'advertiser',
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'game_type'        => null,
            ],
            [
                'id'                => (string) Str::uuid(),
                'name'              => 'Michael Karisa',
                'email'             => 'michaelkarisa49@gmail.com',
                'phone'             => '+254733000004',
                'password'          => Hash::make('00000000'),
                'email_verified_at' => null,
                'role'              => 'broadcaster',
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'rank'              => 3.1,
                'game_type'         => 'football',
            ],
            [
                'id'                => (string) Str::uuid(),
                'name'              => 'Grace Achieng',
                'email'             => 'grace.achieng@gmail.com',
                'phone'             => '+254744000005',
                'password'          => Hash::make('00000000'),
                'email_verified_at' => now(),
                'role'              => 'advertiser',
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'game_type'         => null,
            ],
        ];

        foreach ($extra as $i => [$name, $email, $phone, $role]) {
            $users[] = [
                'id'                => (string) Str::uuid(),
                'name'              => $name,
                'email'             => $email,
                'phone'             => $phone,
                'password'          => Hash::make('00000000'),
                'email_verified_at' => now(),
                'role'              => $role,
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'rank'              => $role === 'broadcaster' ? round(1 + $i * 0.7, 1) : null,
                'game_type'         => $role === 'broadcaster' ? 'football' : null,
            ];
        }

        foreach ($users as $userData) {

            $role = $userData['role'];
           // unset($userData['role']);

            $user = User::create($userData);

            $user->assignRole($role);
        }

        // Assign superadmin role to admin user
        $adminId = User::where(
            'email',
            env('ADMIN_EMAIL', 'admin@dimbacast.com')
        )->value('id');

        $superAdmin = User::find($adminId);

        if ($superAdmin) {
            $superAdmin->assignRole('superadmin');
        }

        // Demo advertisers need the advertiser profile real sign-ups fill in, or they can't post ads.
        // Categories vary; the betting advertiser has a verified licence; the first two may sponsor leagues.
        $categories = ['betting', 'telecom', 'retail', 'fmcg', 'alcohol', 'banking'];
        User::where('role', 'advertiser')->orderBy('email')->get()->each(function (User $u, int $i) use ($categories) {
            $category = $categories[$i % count($categories)];
            $licensed = $category === 'betting';
            \App\Models\AdvertiserProfile::firstOrCreate(['user_id' => $u->id], [
                'business_name'       => $u->name . ' Ltd',
                'category'            => $category,
                'advertising_summary' => "Demo {$category} advertiser promoting products and offers during football broadcasts.",
                'website'             => 'https://example.com/' . Str::slug($u->name),
                'license_number'      => $licensed ? 'BCLB-' . random_int(10000, 99999) : null,
                'license_verified_at' => $licensed ? now() : null,
                'policy_accepted_at'  => now(),
                // Four advertisers are vetted; the last is still waiting (so the vetting queue has someone in it).
                'vetting_status'      => $i < 4 ? 'approved' : 'pending',
                'vetted_at'           => $i < 4 ? now() : null,
                'league_sponsor_requested_at' => $i < 3 ? now() : null,
                'league_sponsor_approved_at'  => $i < 2 ? now() : null,
            ]);
        });
    }
}