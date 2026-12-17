<?php

namespace App\Services;

use App\Models\Login;
use App\Models\User;
use App\Models\AdvertiserProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthService
{
    public function __construct(private AuditLogService $audit, private EmailVerificationService $verification, private PrivacyService $privacy) {}

    /**
     * Creates the account in an UNVERIFIED state and emails a one-time code. No token is issued until the
     * code is confirmed (see verifyEmail()).
     */
    public function register(array $data): array
    {
        // Public sign-up can only ever produce a broadcaster or an advertiser.
        $role = in_array($data['role'] ?? null, ['broadcaster', 'advertiser'], true) ? $data['role'] : 'broadcaster';

        $user = DB::transaction(function () use ($data, $role) {
            // A half-finished sign-up (never verified) must not block the real owner of that email/phone.
            User::withTrashed()
                ->whereNull('email_verified_at')
                ->where(fn ($q) => $q->where('email', $data['email'])->orWhere('phone', $data['phone']))
                ->get()
                ->each->forceDelete();

            $user = User::create([
                'name'      => $data['name'],
                'email'     => $data['email'],
                'phone'     => $data['phone'],
                'game_type' => 'football',
                'role'      => $role,
                'password'  => Hash::make($data['password']),
                'status'    => 'active',
            ]);
            $user->assignRole($role);

            // Proof of what they agreed to, and which version of the text, at the moment they signed up.
            $this->privacy->recordConsent($user, 'terms_privacy', true, $data['terms_version'] ?? null);
            $this->privacy->recordConsent($user, 'marketing', filter_var($data['marketing_consent'] ?? false, FILTER_VALIDATE_BOOLEAN), $data['terms_version'] ?? null);

            if ($role === 'advertiser') {
                $this->createAdvertiserProfile($user, $data);
            }

            return $user;
        });

        $this->verification->send($user, force: true);

        $this->audit->log('registered', 'auth', 'User registered (awaiting email verification)', [
            'email' => $user->email,
            'role'  => $user->role,
        ], $user, userId: $user->id);

        return [
            'email'                 => $user->email,
            'requires_verification' => true,
            'resend_in'             => EmailVerificationService::RESEND_SECONDS,
        ];
    }

    /** Confirm the emailed code, mark the email verified and sign the person in. */
    public function verifyEmail(string $email, string $code): array
    {
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->fail('Invalid verification code.', 422);
        }

        if ($user->email_verified_at) {
            $this->fail('This email is already verified. Please log in.', 409);
        }

        if ($error = $this->verification->check($email, $code)) {
            $this->fail($error, 422);
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        $this->audit->log('email_verified', 'auth', 'Email verified', [], $user, userId: $user->id);

        return $this->signIn($user);
    }

    /** Send a new code. Silent for unknown / already-verified emails so it can't be used to probe accounts. */
    public function resendVerification(string $email): int
    {
        $user = User::where('email', $email)->whereNull('email_verified_at')->first();

        if (! $user) {
            return EmailVerificationService::RESEND_SECONDS;
        }

        $wait = $this->verification->cooldown($email);
        if ($wait > 0) {
            abort(response()->json([
                'success' => false,
                'message' => "Please wait {$wait}s before requesting another code.",
                'errors'  => null,
                'data'    => ['retry_after' => $wait],
            ], 429));
        }

        $this->verification->send($user);

        return EmailVerificationService::RESEND_SECONDS;
    }

    private function fail(string $message, int $status, mixed $data = null): never
    {
        abort(response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => null,
            'data'    => $data,
        ], $status));
    }

    /** Record the login, issue a fresh token and build the payload the frontend stores. */
    private function signIn(User $user): array
    {
        Login::create(['user_id' => $user->id]);

        $user->tokens()->delete();
        $token = $user->createToken('api-token')->plainTextToken;

        $this->audit->log('login', 'auth', 'User logged in', [], $user, userId: $user->id);

        return [
            'token' => $token,
            'user'  => $this->userPayload($user),
        ];
    }

    private function createAdvertiserProfile(User $user, array $data): AdvertiserProfile
    {
        $licensePath = ($data['license_file'] ?? null) instanceof UploadedFile
            ? $data['license_file']->store('licenses', 'public')
            : null;

        return AdvertiserProfile::create([
            'user_id'             => $user->id,
            'business_name'       => $data['business_name'],
            'category'            => $data['category'],
            'advertising_summary' => $data['advertising_summary'],
            'website'             => $data['website'] ?? null,
            'license_number'      => $data['license_number'] ?? null,
            'license_path'        => $licensePath,
            'policy_accepted_at'  => now(),
        ]);
    }

    public function login(array $data): array
    {
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $this->audit->log('failed_login', 'auth', 'Login failed', ['email' => $data['email']]);

            $this->fail('Invalid credentials', 401);
        }

        if ($user->status === 'suspended') {
            $this->fail('Your account has been suspended. Contact support.', 403);
        }

        if (! $user->email_verified_at) {
            // Correct password but the email was never confirmed: send a fresh code (if the cooldown allows)
            // and tell the frontend to open the verification page.
            $this->verification->send($user);

            $this->fail('Please verify your email to continue. We sent you a code.', 403, [
                'requires_verification' => true,
                'email'                 => $user->email,
            ]);
        }

        return $this->signIn($user);
    }

    public function changePassword(User $user, array $data): void
    {
        if (! Hash::check($data['old_password'], $user->password)) {
            abort(response()->json([
                'success' => false,
                'message' => 'Current password is incorrect',
                'errors'  => null,
                'data'    => null,
            ], 401));
        }

        $user->update(['password' => Hash::make($data['new_password'])]);

        $this->audit->log('password_changed', 'auth', 'Password changed', [], $user, userId: $user->id);
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();

        $this->audit->log('logout', 'auth', 'User logged out', [], $user, userId: $user->id);
    }

    public function deleteUser(User $user): void
    {
        $id    = $user->id;
        $email = $user->email;

        $user->tokens()->delete();
        $user->delete();

        $this->audit->log('deleted', 'users', 'User deleted', [
            'user_id' => $id,
            'email'   => $email,
        ]);
    }

    /**
     * Build the user payload returned after login/register.
     * Includes both the legacy `role` string AND the Spatie `roles` array
     * so the frontend can use either.
     */
    private function userPayload(User $user): array
    {
        $profile = $user->hasRole('advertiser') ? $user->advertiserProfile : null;

        return [
            'id'     => $user->id,
            'name'   => $user->name,
            'email'  => $user->email,
            'phone'  => $user->phone,
            'role'   => $user->role,
            'roles'  => $user->getRoleNames()->toArray(),
            'status' => $user->status,
            'camera' => $this->cameras($user),
            'quality'=> $this->quality($user),
            'game_type' => $user->game_type,
            'admin_scopes' => array_values(array_filter([
                $user->hasAdminScope('finance') && $user->isAnyAdmin() ? 'finance' : null,
                $user->hasAdminScope('content') && $user->isAnyAdmin() ? 'content' : null,
                $user->isSuperAdmin() ? 'super' : null,
            ])),
            'ads_enabled' => $user->hasRole('broadcaster') ? $user->planAllows('ads_enabled') : null,
            'advertiser'  => $profile ? [
                'business_name'     => $profile->business_name,
                'category'          => $profile->category,
                'category_label'    => $profile->category_label,
                'requires_license'  => $profile->requires_license,
                'license_verified'  => $profile->license_verified_at !== null,
                'can_advertise'     => $profile->canAdvertise(),
                'vetting_status'    => $profile->vetting_status,
                'blocked_reason'    => $profile->blockedReason(),
                'is_league_sponsor' => $profile->is_league_sponsor,
                'league_sponsor_requested' => $profile->league_sponsor_requested_at !== null,
            ] : null,
        ];
    }

    private function cameras(User $user):int{
     $c = $user->cameras();
     return $c;
   }

    private function quality(User $user):int{
     $q = $user->quality();
     return $q;
   }
}
