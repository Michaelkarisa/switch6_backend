<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The one-time code sent at sign-up. Deliberately NOT queued: it is sent while the person waits on the
 * verification page, so it must not depend on a queue worker being up.
 */
class EmailVerificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $code,
        public readonly User $user,
        public readonly int $ttlMinutes = 10,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            to:      [$this->user->email],
            subject: 'Your DimbaCast verification code is ' . $this->code,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emailverification',
            with: [
                'userName'   => $this->user->name,
                'code'       => $this->code,
                'ttlMinutes' => $this->ttlMinutes,
                'pageUrl'    => rtrim((string) config('app.frontend_url'), '/') . '/verify-email?email=' . urlencode($this->user->email),
            ],
        );
    }
}
