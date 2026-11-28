<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * The M-Pesa payment details shown on a donation banner: a Till (Buy Goods), a Paybill with an account number, or a
 * phone number for Send Money. Pure validation and wording, so it can be used (and tested) without the framework.
 */
final class BannerDetails
{
    public const KINDS = ['till', 'paybill', 'send_money'];

    /**
     * @return array{kind:string,number:string,account:?string}
     *
     * @throws ValidationException
     */
    public static function normalise(string $kind, string $number, ?string $account = null): array
    {
        // Spaces, dashes and a leading + are formatting; any other character is a typo that must not be silently
        // dropped, or donations could go to the wrong till.
        if (preg_match('/[^\d\s\-+]/', $number)) {
            throw ValidationException::withMessages(['number' => ['Use digits only (spaces and dashes are fine).']]);
        }
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        if ($kind === 'send_money') {
            if (! preg_match('/^(254[17]\d{8}|0[17]\d{8})$/', $digits)) {
                throw ValidationException::withMessages(['number' => ['Enter a valid Safaricom number, like 0712 345 678.']]);
            }

            return ['kind' => $kind, 'number' => str_starts_with($digits, '254') ? '0' . substr($digits, 3) : $digits, 'account' => null];
        }

        if (! in_array($kind, ['till', 'paybill'], true)) {
            throw ValidationException::withMessages(['kind' => ['Choose Till, Paybill or Send Money.']]);
        }
        if (! preg_match('/^\d{5,7}$/', $digits)) {
            throw ValidationException::withMessages(['number' => [($kind === 'till' ? 'A till' : 'A paybill') . ' number is 5 to 7 digits.']]);
        }

        if ($kind === 'paybill') {
            $account = trim((string) $account);
            if ($account === '' || ! preg_match('/^[A-Za-z0-9 _.#\-]{1,20}$/', $account)) {
                throw ValidationException::withMessages(['account' => ['Enter the account number donors should use (up to 20 letters or digits).']]);
            }

            return ['kind' => $kind, 'number' => $digits, 'account' => $account];
        }

        return ['kind' => $kind, 'number' => $digits, 'account' => null];
    }

    /** "0712 345 678" for a phone, the plain digits for a till or paybill. */
    public static function display(string $kind, string $number): string
    {
        return $kind === 'send_money' && strlen($number) === 10
            ? substr($number, 0, 4) . ' ' . substr($number, 4, 3) . ' ' . substr($number, 7)
            : $number;
    }

    public static function label(string $kind): string
    {
        return match ($kind) {
            'till'       => 'Buy Goods',
            'paybill'    => 'Paybill',
            default      => 'Send Money',
        };
    }

    /** One line a stream overlay or caption can show, e.g. "M-PESA Paybill · Business no. 123456 · Account GOALS". */
    public static function instruction(array $banner): string
    {
        $kind   = (string) ($banner['kind'] ?? '');
        $number = self::display($kind, (string) ($banner['number'] ?? ''));

        return match ($kind) {
            'till'    => "M-PESA Buy Goods · Till {$number}",
            'paybill' => "M-PESA Paybill · Business no. {$number} · Account " . ($banner['account'] ?? ''),
            default   => "M-PESA Send Money · {$number}",
        };
    }
}
