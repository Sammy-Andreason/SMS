<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PUSH_DRIVER=fcm: one message to one token through the FCM HTTP v1 API (S10). An answer of 404 whose error says
 * UNREGISTERED is TokenGone; any other refusal is Failed, INVALID_ARGUMENT included. Not reaching FCM at all (or its
 * token endpoint) throws, so the job tries again.
 */
final readonly class FcmTransport implements PushTransport
{
    public function __construct(private FcmAccessToken $accessToken) {}

    public function send(PushMessage $message, string $token): PushResult
    {
        $project = config()->string('push.fcm.project_id', '');
        if ($project === '') {
            throw new RuntimeException('FCM: push.fcm.project_id is not set (FCM_PROJECT_ID).');
        }

        $response = Http::withToken($this->accessToken->get())
            ->acceptJson()
            ->post('https://fcm.googleapis.com/v1/projects/'.rawurlencode($project).'/messages:send', [
                'message' => [
                    'token' => $token,
                    'data' => $message->data(),
                    'notification' => $message->notification(),
                ],
            ]);

        if ($response->successful()) {
            return PushResult::Sent;
        }

        return $response->status() === 404 && self::unregistered($response) ? PushResult::TokenGone : PushResult::Failed;
    }

    /** Whether FCM's error names UNREGISTERED: in an FcmError detail's errorCode, or (older answers) as the status. */
    private static function unregistered(Response $response): bool
    {
        $codes = [$response->json('error.status')];
        $details = $response->json('error.details');

        foreach (is_array($details) ? $details : [] as $detail) {
            $codes[] = is_array($detail) ? ($detail['errorCode'] ?? null) : null;
        }

        return in_array('UNREGISTERED', $codes, true);
    }
}
