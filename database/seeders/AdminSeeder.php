<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Str;
/**
 * Seeds the admin roles (superadmin, admin_finance, admin_content) + permissions and creates the first superadmin user.
 *
 * Run: php artisan db:seed --class=AdminSeeder
 *
 * On production set ADMIN_EMAIL / ADMIN_PASSWORD in .env before seeding,
 * then rotate ADMIN_PASSWORD immediately after first login.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        // ── Permissions ────────────────────────────────────────────────────
        $permissions = [
            // Users
            'view users', 'edit users', 'suspend users', 'delete users', 'impersonate users',

            // Matches
            'view all matches', 'force delete matches', 'reassign matches',

            // Plans & Subscriptions
            'manage plans', 'grant subscriptions', 'revoke subscriptions', 'extend subscriptions',

            // Advertisements & Payments
            'manage advertisements', 'manage payments', 'view revenue',

            // System
            'view analytics', 'view audit logs', 'manage cache', 'manage queue',

            // Notifications
            'broadcast notifications',
        ];

        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api']);
        }

        // ── Roles ──────────────────────────────────────────────────────────

        // superadmin → all permissions
        $superAdmin = Role::firstOrCreate(['name' => 'superadmin', 'guard_name' => 'api']);
        $superAdmin->syncPermissions(Permission::all());

        // admin_finance → subscriptions, ads, payments, revenue
        $finance = Role::firstOrCreate(['name' => 'admin_finance', 'guard_name' => 'api']);
        $finance->syncPermissions(Permission::whereIn('name', [
            'view users', 'manage plans', 'grant subscriptions', 'revoke subscriptions',
            'extend subscriptions', 'manage advertisements', 'manage payments', 'view revenue',
        ])->get());

        // admin_content → matches, clubs, leagues, players, referees
        $content = Role::firstOrCreate(['name' => 'admin_content', 'guard_name' => 'api']);
        $content->syncPermissions(Permission::whereIn('name', [
            'view users', 'view all matches', 'reassign matches', 'view analytics',
        ])->get());

        // The old catch-all "admin" role no longer exists: anyone who had it becomes a content admin.
        if ($legacy = Role::where('name', 'admin')->where('guard_name', 'api')->first()) {
            User::role('admin', 'api')->get()->each(function (User $u) {
                $u->removeRole('admin');
                $u->assignRole('admin_content');
                $u->update(['role' => 'admin_content']);
            });
            $legacy->delete();
        }

        // ── First superadmin user ──────────────────────────────────────────
        $email    = env('ADMIN_EMAIL',    'admin@dimbacast.com');
        $password = env('ADMIN_PASSWORD', '00000000');

        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'name'              => 'Admin User',
                'email'             => $email,
                'phone'             => '+254700000001',
                'password'          => Hash::make($password),
                'email_verified_at' => now(),
                'role'              => 'superadmin',
                'remember_token'    => Str::random(10),
                'created_at'        => now(),
                'updated_at'        => now(),
                'rank'              =>null,
            ]
        );

        $user->assignRole('superadmin');

        $this->command->info("Admin seeded. Email: {$email}");
        $this->command->warn('Change ADMIN_PASSWORD in .env and rotate after first login!');
    }
}
