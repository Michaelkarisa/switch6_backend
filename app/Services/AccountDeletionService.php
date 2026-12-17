<?php

namespace App\Services;

use App\Mail\AccountDeletionMail;
use App\Models\AccountDeletionCode;
use App\Models\Advertisement;
use App\Models\FacebookConnection;
use App\Models\MatchModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Delete my account", in two proofs of ownership: the current password, then a code emailed to the address on the account.
 *
 *   1. request(): checks the password, then emails a six-digit code (valid 10 minutes, 5 tries, one per minute).
 *   2. confirm(): checks the code, then erases the account.
 *
 * Erasure removes or overwrites everything that identifies the person. The account row itself is kept as an anonymous
 * placeholder, because payments, matches and ad records the law or other users depend on still point at it.
 */
class AccountDeletionService
{
    public const TTL_MINUTES    = 10;
    public const MAX_ATTEMPTS   = 5;
    public const RESEND_SECONDS = 60;

    public function __construct(private AuditLogService $audit) {}

    /** Things that must be finished before the account can go. Empty = free to delete. @return string[] */
    public function blockers(User $user): array
    {
        $out = [];

        if ($user->isAnyAdmin()) {
            $out[] = 'Administrator accounts have to be removed by another administrator.';
        }
        if (MatchModel::where('author_id', $user->id)->where('status', 'live')->exists()) {
            $out[] = 'You have a match that is live right now. End it first.';
        }
        if (Advertisement::where('user_id', $user->id)->where('status', 'active')->exists()) {
            $out[] = 'You have active ad campaigns. Pause or end them first so nothing paid for is lost.';
        }

        return $out;
    }

    /** Step 1. @return array{resend_in:int,expires_in_minutes:int} */
    public function request(User $user, string $password): array
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'That password is not correct.']);
        }
        if ($blockers = $this->blockers($user)) {
            throw ValidationException::withMessages(['account' => $blockers]);
        }

        $row = AccountDeletionCode::where('user_id', $user->id)->first();
        $wait = $row ? max(0, self::RESEND_SECONDS - (int) $row->sent_at->diffInSeconds(now(), true)) : 0;
        if ($wait > 0) {
            return ['resend_in' => $wait, 'expires_in_minutes' => self::TTL_MINUTES];
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        AccountDeletionCode::updateOrCreate(['user_id' => $user->id], [
            'code_hash'  => Hash::make($code),
            'attempts'   => 0,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            'sent_at'    => now(),
        ]);

        try {
            Mail::to($user->email)->send(new AccountDeletionMail($code, $user, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            Log::error('Failed to send account deletion email', ['user' => $user->id, 'error' => $e->getMessage()]);
        }

        $this->audit->log('account_deletion_requested', 'auth', 'Account deletion code sent', [], $user, userId: $user->id);

        return ['resend_in' => self::RESEND_SECONDS, 'expires_in_minutes' => self::TTL_MINUTES];
    }

    /** Step 2: check the code and, if right, erase. Throws a validation error (field "code") otherwise. */
    public function confirm(User $user, string $code): void
    {
        $row = AccountDeletionCode::where('user_id', $user->id)->first();

        $fail = fn (string $m) => throw ValidationException::withMessages(['code' => $m]);

        if (! $row)                        { $fail('No code was requested. Start again and enter your password first.'); }
        if ($row->expires_at->isPast())    { $row->delete(); $fail('This code has expired. Request a new one.'); }
        if ($row->attempts >= self::MAX_ATTEMPTS) { $row->delete(); $fail('Too many incorrect attempts. Request a new code.'); }
        if (! Hash::check($code, $row->code_hash)) {
            $row->increment('attempts');
            $left = self::MAX_ATTEMPTS - $row->attempts;
            $fail($left > 0 ? "Incorrect code. {$left} attempt" . ($left === 1 ? '' : 's') . ' left.' : 'Too many incorrect attempts. Request a new code.');
        }
        if ($blockers = $this->blockers($user)) {
            throw ValidationException::withMessages(['account' => $blockers]);
        }

        $this->erase($user);
    }

    /** Remove or overwrite everything that identifies the person, in one transaction. */
    private function erase(User $user): void
    {
        $id   = $user->id;
        $role = $user->role;
        $hash = hash_hmac('sha256', Str::lower($user->email), (string) config('app.key'));

        $licence = $user->advertiserProfile?->makeVisible('license_path')->license_path;

        DB::transaction(function () use ($user, $id, $role, $hash) {
            $user->tokens()->delete();                                   // signed out everywhere
            $user->notifications()->delete();
            DB::table('logins')->where('user_id', $id)->delete();
            DB::table('user_consents')->where('user_id', $id)->delete();
            DB::table('email_verification_codes')->where('email', $user->email)->delete();
            DB::table('settings')->where('user_id', $id)->delete();
            DB::table('advertiser_profiles')->where('user_id', $id)->delete();
            // Match recordings are kept only while the account is active: detach them now. (The files on the media server are removed by that server's own clean-up job.)
            DB::table('matches')->where('author_id', $id)->update(['replay_url' => null, 'replay_posted_at' => null]);
            FacebookConnection::withTrashed()->where('user_id', $id)->forceDelete();   // holds a page access token

            // Security logs keep that something happened, not who or from where.
            DB::table('logs')->where('user_id', $id)->update(['ip_address' => null, 'user_agent' => null, 'metadata' => null]);

            // Proof that the erasure happened, with no personal data in it.
            DB::table('data_erasure_log')->insert([
                'id'          => (string) Str::uuid(),
                'subject_hash' => $hash,
                'role'        => $role,
                'reason'      => 'user_request',
                'erased'      => 'Name, email, phone, password, sign-in history, notifications, preferences, consent records, advertiser profile and licence, match recordings, connected Facebook pages, IP and device details in security logs.',
                'retained'    => 'Payment and ad-delivery records (tax and accounting law, up to 7 years, no longer linked to a name); matches, clubs, players and results (public sports record, no longer linked to a name).',
                'erased_at'   => now(),
            ]);

            // The account becomes an anonymous placeholder, then is closed.
            $user->forceFill([
                'name'           => 'Deleted user',
                'email'          => "deleted-{$id}@deleted.invalid",
                'phone'          => null,
                'password'       => Hash::make(Str::random(64)),
                'status'         => 'deleted',
                'isverified'     => false,
                'remember_token' => null,
            ])->save();
            $user->syncRoles([]);
            AccountDeletionCode::where('user_id', $id)->delete();
            $user->delete();                                             // soft delete: keeps the rows other records point to
        });

        // Files go last, after the database has committed.
        if ($licence) {
            try {
                Storage::disk('public')->delete($licence);
            } catch (\Throwable $e) {
                Log::warning('Could not delete licence file during erasure', ['path' => $licence]);
            }
        }
    }
}
