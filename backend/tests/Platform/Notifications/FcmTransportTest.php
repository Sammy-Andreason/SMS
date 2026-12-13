<?php

declare(strict_types=1);

use App\Platform\Notifications\Push\FcmAccessToken;
use App\Platform\Notifications\Push\FcmTransport;
use App\Platform\Notifications\Push\PushMessage;
use App\Platform\Notifications\Push\PushResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const FCM_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const FCM_SEND_URL = 'https://fcm.googleapis.com/v1/projects/hillview-push/messages:send';

/** A base64url segment of a JWT, decoded. */
function jwtPart(string $segment): string
{
    return (string) base64_decode(strtr($segment, '-_', '+/'), true);
}

it('signs a service-account JWT and caches the access token', function (): void {
    $public = useFcmTestCredentials();
    Http::preventStrayRequests();
    Http::fake([FCM_TOKEN_URL => Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3599, 'token_type' => 'Bearer'])]);

    expect(app(FcmAccessToken::class)->get())->toBe('ya29.test-token')
        ->and(app(FcmAccessToken::class)->get())->toBe('ya29.test-token');

    // Exchanged once: the second answer came from the cache.
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($public): bool {
        $assertion = $request['assertion'];
        expect($request->url())->toBe(FCM_TOKEN_URL)
            ->and($request->method())->toBe('POST')
            ->and($request['grant_type'])->toBe('urn:ietf:params:oauth:grant-type:jwt-bearer')
            ->and($assertion)->toBeString();

        [$header, $claims, $signature] = explode('.', is_string($assertion) ? $assertion : '');
        $verified = openssl_verify("{$header}.{$claims}", jwtPart($signature), $public, OPENSSL_ALGO_SHA256);
        $head = json_decode(jwtPart($header), true);
        $decoded = json_decode(jwtPart($claims), true);
        $body = is_array($decoded) ? $decoded : [];

        expect($verified)->toBe(1)
            ->and($head)->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
            ->and(array_keys($body))->toEqualCanonicalizing(['iss', 'scope', 'aud', 'iat', 'exp'])
            ->and($body['iss'] ?? null)->toBe('push@hillview-push.iam.gserviceaccount.com')
            ->and($body['scope'] ?? null)->toBe('https://www.googleapis.com/auth/firebase.messaging')
            ->and($body['aud'] ?? null)->toBe(FCM_TOKEN_URL)
            ->and(is_int($body['exp'] ?? null) && is_int($body['iat'] ?? null) ? $body['exp'] - $body['iat'] : null)->toBe(3600);

        return true;
    });
});

it('posts the v1 message to the project endpoint', function (): void {
    useFcmTestCredentials();
    Http::preventStrayRequests();
    Http::fake([
        FCM_TOKEN_URL => Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3599]),
        FCM_SEND_URL => Http::sequence()
            ->push(['name' => 'projects/hillview-push/messages/1'])
            ->push(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.', 'details' => [
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED'],
            ]]], 404)
            ->push(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token', 'details' => [
                ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT'],
            ]]], 400)
            ->push(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => 'Not found']], 404)
            ->push('Service Unavailable', 503),
    ]);

    $transport = app(FcmTransport::class);
    $message = new PushMessage('attendance.absent', '019b0000-0000-7000-8000-000000000001', '019b0000-0000-7000-8000-000000000002');

    expect($transport->send($message, 'device-token-1'))->toBe(PushResult::Sent)
        ->and($transport->send($message, 'device-token-2'))->toBe(PushResult::TokenGone)
        ->and($transport->send($message, 'device-token-3'))->toBe(PushResult::Failed)
        // A 404 that does not say UNREGISTERED (a wrong project) keeps the token.
        ->and($transport->send($message, 'device-token-4'))->toBe(PushResult::Failed)
        ->and($transport->send($message, 'device-token-5'))->toBe(PushResult::Failed);

    $sends = Http::recorded(fn (Request $request): bool => $request->url() === FCM_SEND_URL);
    expect($sends)->toHaveCount(5);

    $first = $sends->first()[0] ?? null;
    if (! $first instanceof Request) {
        throw new LogicException('No message was posted.');
    }
    expect($first->method())->toBe('POST')
        ->and($first->header('Authorization'))->toBe(['Bearer ya29.test-token'])
        ->and($first->data())->toBe(['message' => [
            'token' => 'device-token-1',
            'data' => [
                'type' => 'attendance.absent',
                'school_id' => '019b0000-0000-7000-8000-000000000001',
                'record_id' => '019b0000-0000-7000-8000-000000000002',
            ],
            'notification' => ['title' => 'New notice', 'body' => 'Open the app to read it.'],
        ]]);

    // A message with no record sends an empty record_id: FCM data values are strings.
    expect((new PushMessage('attendance.absent', 'school', null))->data())->toBe(['type' => 'attendance.absent', 'school_id' => 'school', 'record_id' => '']);
});
