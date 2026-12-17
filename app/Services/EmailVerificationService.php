<?php

namespace App\Services;

use App\Mail\EmailVerificationMail;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Six-digit one-time codes that prove a person owns the email they registered with.
 * A code is valid for TTL_MINUTES, can be guessed at most MAX_ATTEMPTS times, and a new one
 * can be requested at most once every RESEND_SECONDS.
 */
class EmailVerificationService
{
    public const TTL_MINUTES   = 10;
    public const MAX_ATTEMPTS  = 5;
    public const RESEND_SECONDS = 60;

    /** Seconds the person still has to wait before another code can be sent (0 = send now). */
    public function cooldown(string $email): int
    {
        $row = EmailVerificationCode::where('email', $email)->first();
        if (! $row) {
            return 0;
        }

        return max(0, self::RESEND_SECONDS - (int) $row->sent_at->diffInSeconds(now(), true));
    }

    /** Create a fresh code for the user and email it. Returns false when it was skipped because of the cooldown. */
    public function send(User $user, bool $force = false): bool
    {
        if (! $force && $this->cooldown($user->email) > 0) {
            return false;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        EmailVerificationCode::updateOrCreate(
            ['email' => $user->email],
            [
                'code_hash'  => Hash::make($code),
                'attempts'   => 0,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
                'sent_at'    => now(),
            ],
        );

        try {
            // Sent inline (not queued): the person is staring at the verification page waiting for it.
            Mail::to($user->email)->send(new EmailVerificationMail($code, $user, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            Log::error('Failed to send verification email', ['email' => $user->email, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /**
     * Check a code. Returns null on success (and consumes it) or a message explaining why it failed.
     */
    public function check(string $email, string $code): ?string
    {
        $row = EmailVerificationCode::where('email', $email)->first();

        if (! $row) {
            return 'No verification code found. Request a new one.';
        }
        if ($row->expires_at->isPast()) {
            $row->delete();
            return 'This code has expired. Request a new one.';
        }
        if ($row->attempts >= self::MAX_ATTEMPTS) {
            $row->delete();
            return 'Too many incorrect attempts. Request a new code.';
        }
        if (! Hash::check($code, $row->code_hash)) {
            $row->increment('attempts');
            $left = self::MAX_ATTEMPTS - $row->attempts;
            return $left > 0
                ? "Incorrect code. {$left} attempt" . ($left === 1 ? '' : 's') . ' left.'
                : 'Too many incorrect attempts. Request a new code.';
        }

        $row->delete();

        return null;
    }
}
