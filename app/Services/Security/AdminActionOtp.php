<?php

namespace App\Services\Security;

use App\Mail\BrandedPlatformMail;
use App\Mail\PlatformNotificationMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A six-digit code emailed to the signed-in team member to confirm one sensitive change.
 * The code is stored hashed, is bound to the exact change it was sent for (a fingerprint),
 * expires after a few minutes, allows a few wrong tries and works once.
 */
class AdminActionOtp
{
    public const MINUTES = 10;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_SECONDS = 60;

    /** Sends a new code. Returns the seconds to wait instead when one was sent too recently. */
    public function send(User $admin, string $purpose, string $fingerprint, array $details, string $locale): ?int
    {
        $throttle = "admin-otp-send:{$admin->id}:{$purpose}";
        if (RateLimiter::tooManyAttempts($throttle, 1)) {
            return RateLimiter::availableIn($throttle);
        }
        RateLimiter::hit($throttle, self::RESEND_SECONDS);

        $code = (string) random_int(100000, 999999);
        Cache::put($this->key($admin, $purpose), ['hash' => Hash::make($code), 'fingerprint' => $fingerprint, 'attempts' => 0], now()->addMinutes(self::MINUTES));

        $t = fn ($k, $p = []) => trans('notifications.admin_otp.'.$k, $p, $locale);
        Mail::to($admin->email)->send(new BrandedPlatformMail(PlatformNotificationMail::layoutData($locale, 'critical', [
            'subject' => $t('subject'), 'preheader' => $t('preheader'), 'headline' => $t('headline'),
            'body' => $t('body', ['name' => $admin->name]), 'note' => $t('note', ['minutes' => self::MINUTES]),
        ], [
            'details' => array_merge([[$t('code'), $code]], $details),
            'category' => trans('notifications.categories.security', [], $locale),
        ]), $locale));

        return null;
    }

    /** 'ok', or why the code was refused: 'missing' (none or expired), 'mismatch' (sent for another change), 'locked', 'wrong'. */
    public function verify(User $admin, string $purpose, string $fingerprint, string $code): string
    {
        $key = $this->key($admin, $purpose);
        $entry = Cache::get($key);
        if (! $entry) {
            return 'missing';
        }
        if (! hash_equals($entry['fingerprint'], $fingerprint)) {
            return 'mismatch';
        }
        if ($entry['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);

            return 'locked';
        }
        if (! Hash::check($code, $entry['hash'])) {
            $entry['attempts']++;
            Cache::put($key, $entry, now()->addMinutes(self::MINUTES));

            return $entry['attempts'] >= self::MAX_ATTEMPTS ? 'locked' : 'wrong';
        }
        Cache::forget($key);

        return 'ok';
    }

    /** Masks an address for display: z***@gmail.com */
    public static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 1).'***@'.$domain;
    }

    private function key(User $admin, string $purpose): string
    {
        return "admin-otp:{$admin->id}:{$purpose}";
    }
}
