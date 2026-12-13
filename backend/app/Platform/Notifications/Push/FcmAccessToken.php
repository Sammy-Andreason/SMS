<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * An OAuth access token for FCM, from the service account in `push.fcm.credentials` (S10; no Firebase package): a
 * JWT signed RS256 with the account's key is exchanged at Google's token endpoint. The token lives an hour and is
 * kept 55 minutes in the platform cache, so a send never meets an expired one.
 */
final class FcmAccessToken
{
    public const string TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const int CACHE_SECONDS = 55 * 60;

    private const int LIFETIME_SECONDS = 3600;

    public function get(): string
    {
        $account = self::serviceAccount();

        /** @var string */
        return Cache::remember('push:fcm:access-token:'.hash('sha256', $account['client_email']), self::CACHE_SECONDS, function () use ($account): string {
            $token = Http::asForm()
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => self::assertion($account['client_email'], $account['private_key']),
                ])
                ->throw()
                ->json('access_token');

            return is_string($token) && $token !== '' ? $token : throw new RuntimeException('FCM: the token endpoint answered no access token.');
        });
    }

    private static function assertion(string $email, string $privateKey): string
    {
        $now = time();
        $segments = [
            self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
            self::base64Url(json_encode([
                'iss' => $email,
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + self::LIFETIME_SECONDS,
            ], JSON_THROW_ON_ERROR)),
        ];

        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256) || ! is_string($signature)) {
            throw new RuntimeException('FCM: the service account key could not sign.');
        }

        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    /**
     * The service account: `push.fcm.credentials` is its JSON, or the path of its JSON file.
     *
     * @return array{client_email: string, private_key: string}
     */
    private static function serviceAccount(): array
    {
        $credentials = trim(config()->string('push.fcm.credentials'));

        // The JSON itself, or a file holding it (nothing when the path cannot be read; no file is named '').
        $json = str_starts_with($credentials, '{') ? $credentials : (is_readable($credentials) ? file_get_contents($credentials) : null);

        $account = is_string($json) ? json_decode($json, true) : null;
        $email = is_array($account) ? ($account['client_email'] ?? null) : null;
        $key = is_array($account) ? ($account['private_key'] ?? null) : null;

        if (! is_string($email) || $email === '' || ! is_string($key) || $key === '') {
            // Names neither the path nor any part of the file.
            throw new RuntimeException('FCM: push.fcm.credentials holds no service account (FCM_CREDENTIALS).');
        }

        return ['client_email' => $email, 'private_key' => $key];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
