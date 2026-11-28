<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;

/** The signed-in user's own preferences and profile. */
class UserAccountService
{
    public function __construct(private AuditLogService $audit) {}

    public function settings(User $user): array
    {
        return Setting::firstOrCreate(['user_id' => $user->id], Setting::DEFAULTS)
            ->only(['match_notifications', 'email_notifications', 'lineup_auto_save', 'theme', 'language', 'timezone']);
    }

    public function updateSettings(User $user, array $data): array
    {
        Setting::firstOrCreate(['user_id' => $user->id], Setting::DEFAULTS)->update($data);
        $this->audit->log('settings_updated', 'settings', 'Settings updated', $data, null, null, $user->id);

        return $this->settings($user);
    }

    public function updateProfile(User $user, array $data): array
    {
        $user->update($data);
        $this->audit->log('profile_updated', 'users', 'Profile updated', array_keys($data), $user, null, $user->id);

        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone];
    }
}
