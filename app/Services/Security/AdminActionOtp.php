<?php

namespace App\Services\Security;

use App\Mail\BrandedPlatformMail;
use App\Mail\PlatformNotificationMail;
use App\Models\AdminOtp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * A six-digit code emailed to the signed-in team member to confirm one sensitive change.
 * Codes live in the admin_otps table (plain code kept on request, checked by its hash), are bound to the exact change it was sent for (a fingerprint),
 * expires after a few minutes, allows a few wrong tries and works once.
 */
class AdminActionOtp
{
    public const MINUTES = 10;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_SECONDS = 60;

    /** Sends a new code. Returns the seconds to wait instead when one was sent too recently. */
    public function send(User $admin, string $purpose, string $fingerprint, array $details, string $locale, ?int $subjectId = null, ?string $ip = null): ?int
    {
        $last = AdminOtp::query()->where('user_id', $admin->id)->where('purpose', $purpose)->latest('id')->first();
        if ($last && $last->created_at->gt(now()->subSeconds(self::RESEND_SECONDS))) {
            return max(1, self::RESEND_SECONDS - (int) $last->created_at->diffInSeconds(now()));
        }

        $code = (string) random_int(100000, 999999);
        DB::transaction(function () use ($admin, $purpose, $fingerprint, $code, $subjectId, $ip) {
            // A new code replaces any earlier open one for the same purpose.
            AdminOtp::query()->where('user_id', $admin->id)->where('purpose', $purpose)->open()->update(['revoked_at' => now()]);
            AdminOtp::create([
                'user_id' => $admin->id, 'purpose' => $purpose, 'subject_id' => $subjectId, 'fingerprint' => $fingerprint,
                'code' => $code, 'code_hash' => Hash::make($code), 'sent_to' => $admin->email, 'expires_at' => now()->addMinutes(self::MINUTES), 'ip' => $ip,
            ]);
        });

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

    /**
     * Matches the code against the admin's latest open row in admin_otps.
     * 'ok' (and the row is marked used), or why it was refused: 'missing' (none, used or expired),
     * 'mismatch' (sent for another change), 'locked' (too many wrong tries), 'wrong'.
     */
    public function verify(User $admin, string $purpose, string $fingerprint, string $code): string
    {
        return DB::transaction(function () use ($admin, $purpose, $fingerprint, $code) {
            $otp = AdminOtp::query()->where('user_id', $admin->id)->where('purpose', $purpose)->open()->latest('id')->lockForUpdate()->first();
            if (! $otp) {
                return 'missing';
            }
            if (! hash_equals($otp->fingerprint, $fingerprint)) {
                return 'mismatch';
            }
            if (! Hash::check($code, $otp->code_hash)) {
                $otp->attempts++;
                if ($otp->attempts >= self::MAX_ATTEMPTS) {
                    $otp->revoked_at = now();
                }
                $otp->save();

                return $otp->revoked_at ? 'locked' : 'wrong';
            }
            $otp->update(['used_at' => now()]);

            return 'ok';
        });
    }

    /** Masks an address for display: z***@gmail.com */
    public static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 1).'***@'.$domain;
    }
}
