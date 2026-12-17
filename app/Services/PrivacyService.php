<?php

namespace App\Services;

use App\Models\Advertisement;
use App\Models\Club;
use App\Models\Login;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the Kenya Data Protection Act 2019 gives a person over their own data: proof of what they agreed to,
 * a copy of the data we hold (access / portability), and a plain account of how it is handled.
 */
class PrivacyService
{
    /** Consent types a person can grant or withdraw. terms_privacy is recorded at sign-up and cannot be withdrawn without closing the account. */
    public const CONSENT_TYPES = ['terms_privacy', 'marketing', 'cookies_preferences', 'cookies_analytics'];

    /** Bump when the Terms or Privacy Policy change in a way that needs fresh agreement. Mirrors frontend lib/legal.ts. */
    public const LEGAL_VERSION = '2026-12-15';

    /* ── Consent ledger ────────────────────────────────────────── */

    public function recordConsent(User $user, string $type, bool $granted, ?string $version = null, ?Request $request = null): void
    {
        $request ??= request();

        $docs = [];
        if ($type === 'terms_privacy') {
            // The server, not the client, says which texts were accepted.
            $docs = ['terms' => \App\Models\LegalDocument::current('terms'), 'privacy' => \App\Models\LegalDocument::current('privacy')];
            $version = $this->legalVersion();
        }

        DB::table('user_consents')->insert([
            'terms_document_id'   => ($docs['terms'] ?? null)?->id,
            'privacy_document_id' => ($docs['privacy'] ?? null)?->id,
            'id'         => (string) \Illuminate\Support\Str::uuid(),
            'user_id'    => $user->id,
            'type'       => $type,
            'version'    => substr($version ?: $this->legalVersion(), 0, 20),
            'granted'    => $granted,
            'ip'         => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** Newest version in force across both documents. */
    public function legalVersion(): string
    {
        return max(\App\Models\LegalDocument::current('terms')?->version ?? self::LEGAL_VERSION,
            \App\Models\LegalDocument::current('privacy')?->version ?? self::LEGAL_VERSION);
    }

    /** The latest decision for each consent type. @return array<string,array{granted:bool,version:string,at:string}> */
    public function currentConsents(User $user): array
    {
        $out = [];
        foreach (DB::table('user_consents')->where('user_id', $user->id)->orderBy('created_at')->get() as $row) {
            $out[$row->type] = ['granted' => (bool) $row->granted, 'version' => $row->version, 'at' => (string) $row->created_at];
        }

        return $out;
    }

    /* ── Access & portability ──────────────────────────────────── */

    /**
     * Everything we hold about the person, in a structured, commonly used, machine-readable form (JSON).
     * Secrets (password hash, tokens, third-party access tokens) are never included.
     */
    public function export(User $user): array
    {
        $section = function (callable $fn) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                return ['unavailable' => true];
            }
        };
        $clean = fn ($rows) => collect($rows)->map(fn ($r) => collect(is_array($r) ? $r : $r->toArray())
            ->except(['password', 'remember_token', 'page_access_token', 'code_hash'])->all())->values()->all();

        return [
            'exported_at' => now()->toIso8601String(),
            'format'      => 'DimbaCast personal data export, version 1',
            'controller'  => 'DimbaCast Broadcast Studio',
            'account'     => $section(fn () => collect($user->toArray())->except(['password', 'remember_token'])->all()),
            'roles'       => $section(fn () => $user->getRoleNames()->all()),
            'settings'    => $section(fn () => $user->settings?->toArray()),
            'advertiser_profile' => $section(fn () => $user->advertiserProfile?->makeVisible('license_path')->toArray()),
            'consents'    => $section(fn () => DB::table('user_consents')->where('user_id', $user->id)->orderBy('created_at')->get()
                                ->map(fn ($c) => ['type' => $c->type, 'version' => $c->version, 'granted' => (bool) $c->granted, 'at' => (string) $c->created_at,
                                    'terms_document_id' => $c->terms_document_id, 'privacy_document_id' => $c->privacy_document_id])->all()),
            'sign_ins'    => $section(fn () => $clean(Login::where('user_id', $user->id)->latest()->limit(500)->get())),
            'matches_created'  => $section(fn () => $clean($user->matches()->get())),
            'clubs_owned'      => $section(fn () => $clean(Club::where('author_id', $user->id)->get())),
            'advertisements'   => $section(fn () => $clean(Advertisement::where('user_id', $user->id)->get())),
            'payments'         => $section(fn () => $clean($user->payments()->get())),
            'subscriptions'    => $section(fn () => $clean($user->subscriptions()->get())),
            'notifications'    => $section(fn () => $clean($user->notifications()->latest()->limit(500)->get())),
        ];
    }

    /* ── How data is handled (public, same for everyone) ───────── */

    /** Collected → used → transported → transformed → kept → disposed, for each kind of data. */
    public function dataHandling(): array
    {
        return [
            'version'    => $this->legalVersion(),
            'controller' => 'DimbaCast Broadcast Studio',
            'law'        => 'Data Protection Act, 2019 (Kenya)',
            'transport'  => [
                'All traffic between your device, our servers and our service providers uses encrypted connections (HTTPS / TLS).',
                'Passwords are never sent anywhere except to sign in; we store only a salted one-way hash.',
                'One-time codes are emailed to you in plain text because that is how email works; we store only a hash and they expire in 10 minutes.',
            ],
            'transformation' => [
                'Passwords and one-time codes are hashed (one-way): we cannot read them back.',
                'Viewer and audience numbers are counted, not tied to named people, and are aggregated into the match, club and advertising reports.',
                'On account deletion, your identifying details are overwritten with placeholders (anonymisation) before the account is closed.',
            ],
            'categories' => [
                ['data' => 'Account details (name, email, phone, role, password hash)', 'purpose' => 'Create and secure your account, sign you in, contact you about the service',
                 'basis' => 'Contract', 'recipients' => 'Our hosting provider and email delivery provider (processors)',
                 'retention' => 'While your account is open', 'disposal' => 'Overwritten and the account closed when you delete it'],
                ['data' => 'Advertiser business details and licence documents', 'purpose' => 'Vet advertisers and meet licensing rules for regulated categories (for example betting)',
                 'basis' => 'Legal obligation, contract', 'recipients' => 'DimbaCast staff who vet advertisers; hosting provider',
                 'retention' => 'While your account is open', 'disposal' => 'Licence file and profile deleted when you delete your account'],
                ['data' => 'Sign-in history', 'purpose' => 'Protect accounts and detect abuse',
                 'basis' => 'Legitimate interest', 'recipients' => 'Our hosting provider',
                 'retention' => 'While your account is open', 'disposal' => 'Deleted when you delete your account'],
                ['data' => 'Security and audit logs (time, action, IP address, device)', 'purpose' => 'Investigate incidents and resolve disputes',
                 'basis' => 'Legitimate interest', 'recipients' => 'Our hosting provider',
                 'retention' => '24 months', 'disposal' => 'Deleted at the end of the period; IP and device details are removed from your entries when you delete your account'],
                ['data' => 'Payment records (amount, M-Pesa reference, status, date)', 'purpose' => 'Process payments and refunds, and keep the financial records the law requires',
                 'basis' => 'Contract, legal obligation', 'recipients' => 'Safaricom (M-Pesa); our accountants and auditors on request',
                 'retention' => 'Up to 7 years after the transaction', 'disposal' => 'Detached from your identity when you delete your account, then deleted at the end of the period'],
                ['data' => 'Matches, clubs, players, lineups and results you create', 'purpose' => 'Run broadcasts and keep the public match record',
                 'basis' => 'Contract', 'recipients' => 'Public viewers (match pages), advertisers (audience figures)',
                 'retention' => 'While the record is useful as match history', 'disposal' => 'Detached from your identity when you delete your account; specific records can be removed on request'],
                ['data' => 'Audience numbers and ad delivery statistics', 'purpose' => 'Show broadcasters their audience and prove delivery to advertisers',
                 'basis' => 'Contract, legitimate interest', 'recipients' => 'Broadcasters and advertisers, in aggregated form',
                 'retention' => 'Up to 7 years (financial evidence of ad delivery)', 'disposal' => 'Aggregated, then deleted at the end of the period'],
                ['data' => 'Consent records (what you agreed to, which version, when)', 'purpose' => 'Prove your choices and honour withdrawals',
                 'basis' => 'Legal obligation', 'recipients' => 'None',
                 'retention' => 'While your account is open', 'disposal' => 'Deleted with your account; a record with no personal data shows that the deletion happened'],
                ['data' => 'Match recordings (replays)', 'purpose' => 'Let you and DimbaCast replay a completed match and review it if there is a dispute or a misconduct report',
                 'basis' => 'Contract, legitimate interest', 'recipients' => 'You; DimbaCast staff; the police, league or federation only where the law allows or requires it',
                 'retention' => 'While your account is active', 'disposal' => 'Deleted when your account is terminated, unless the law requires us to keep a recording longer'],
                ['data' => 'Invoices and payout records', 'purpose' => 'Calculate and pay your share of ad revenue and keep the financial records the law requires',
                 'basis' => 'Contract, legal obligation', 'recipients' => 'Safaricom (M-Pesa); our accountants and auditors on request',
                 'retention' => 'Up to 7 years after the transaction', 'disposal' => 'Detached from your identity when you delete your account, then deleted at the end of the period'],
                ['data' => 'Notifications and preferences', 'purpose' => 'Show you alerts and remember your settings',
                 'basis' => 'Contract', 'recipients' => 'None',
                 'retention' => 'While your account is open', 'disposal' => 'Deleted when you delete your account'],
                ['data' => 'Cookies and browser storage', 'purpose' => 'Keep you signed in, remember your theme and, only if you agree, measure which features are used',
                 'basis' => 'Strictly necessary: contract. Others: consent', 'recipients' => 'None (first-party only)',
                 'retention' => 'Until you clear them or change your choices; consent is asked again after 12 months or a policy change', 'disposal' => 'Clear your browser storage or change your cookie choices at any time'],
            ],
            'your_rights' => ['Be informed', 'Access your data', 'Correct it', 'Delete it', 'Receive a copy you can move (portability)', 'Object to or restrict processing', 'Withdraw consent at any time', 'Complain to the Office of the Data Protection Commissioner (ODPC)'],
        ];
    }
}
