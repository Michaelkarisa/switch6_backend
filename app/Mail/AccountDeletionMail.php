<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The one-time code that confirms a person really wants their account deleted. Not queued: they are waiting for it. */
class AccountDeletionMail extends Mailable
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
            subject: 'Confirm deleting your DimbaCast account (code ' . $this->code . ')',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'accountdeletion',
            with: ['userName' => $this->user->name, 'code' => $this->code, 'ttlMinutes' => $this->ttlMinutes],
        );
    }
}
