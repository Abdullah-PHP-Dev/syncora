<?php

namespace App\Services\Tokens;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * What Meta itself says about a token (GET /debug_token with the app
 * token) - the only source for Facebook expiry dates. Never guesses:
 *
 *  - expires_at 0 -> null (no timer: Page tokens from a long-lived user token);
 *  - inspection failed -> null result (unknown), so callers store no date
 *    rather than an invented one.
 *
 * The token itself is sent to Meta only; nothing here is logged.
 */
class MetaTokenInspector
{
    /**
     * @return array{valid: bool, type: ?string, expires_at: ?Carbon, never_expires: bool,
     *               data_access_expires_at: ?Carbon, scopes: string[]}|null
     */
    public function inspect(?string $token, string $app = 'posts.facebook'): ?array
    {
        $appId = (string) adminSetting($app.'.client_id');
        $secret = (string) adminSetting($app.'.client_secret');

        if (! $token || $appId === '' || $secret === '') {
            return null;
        }

        try {
            $response = Http::timeout(15)->get($this->graph('debug_token'), [
                'input_token' => $token,
                'access_token' => $appId.'|'.$secret,
            ]);
        } catch (\Throwable) {
            return null;
        }

        $data = $response->json('data');
        if (! $response->successful() || ! is_array($data)) {
            return null;
        }

        $expires = (int) ($data['expires_at'] ?? 0);
        $dataAccess = (int) ($data['data_access_expires_at'] ?? 0);

        return [
            'valid' => (bool) ($data['is_valid'] ?? false),
            'type' => $data['type'] ?? null,
            'expires_at' => $expires > 0 ? Carbon::createFromTimestamp($expires) : null,
            'never_expires' => array_key_exists('expires_at', $data) && $expires === 0,
            'data_access_expires_at' => $dataAccess > 0 ? Carbon::createFromTimestamp($dataAccess) : null,
            'scopes' => array_values((array) ($data['scopes'] ?? [])),
        ];
    }

    /** The expiry Meta reports for a token, or null (no timer, or not verifiable). */
    public function expiresAt(?string $token, string $app = 'posts.facebook'): ?Carbon
    {
        return $this->inspect($token, $app)['expires_at'] ?? null;
    }

    /**
     * Expiry from a token response's expires_in when Meta returned one,
     * else from debug_token, else null. Never a default.
     */
    public function expiryFrom(mixed $expiresIn, ?string $token, string $app = 'posts.facebook'): ?Carbon
    {
        return is_numeric($expiresIn) && (int) $expiresIn > 0
            ? now()->addSeconds((int) $expiresIn)
            : $this->expiresAt($token, $app);
    }

    private function graph(string $path): string
    {
        return rtrim(adminSetting('posts.facebook.base_url') ?: 'https://graph.facebook.com/v25.0/', '/').'/'.$path;
    }
}
