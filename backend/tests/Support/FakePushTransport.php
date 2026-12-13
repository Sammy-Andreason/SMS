<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Notifications\Push\PushMessage;
use App\Platform\Notifications\Push\PushResult;
use App\Platform\Notifications\Push\PushTransport;

/** PUSH_DRIVER=fake: records every push instead of sending it. A token named by goneTokens() answers TokenGone. */
final class FakePushTransport implements PushTransport
{
    /** @var list<array{token: string, message: PushMessage}> */
    private array $sent = [];

    /** @var list<string> */
    private array $gone = [];

    public function send(PushMessage $message, string $token): PushResult
    {
        if (in_array($token, $this->gone, true)) {
            return PushResult::TokenGone;
        }

        $this->sent[] = ['token' => $token, 'message' => $message];

        return PushResult::Sent;
    }

    /**
     * @return list<array{token: string, message: PushMessage}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /** @param  list<string>  $tokens  tokens the fake answers TokenGone for from now on */
    public function goneTokens(array $tokens): void
    {
        $this->gone = [...$this->gone, ...$tokens];
    }
}
