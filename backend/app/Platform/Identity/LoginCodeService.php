<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Jobs\SendLoginCode;
use App\Platform\Identity\Models\LoginCode;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class LoginCodeService
{
    /** Hash that no real code produces; compared against when there is no code, so a miss costs what a wrong code costs. */
    private const string DUMMY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    private const string NIL_ID = '00000000-0000-0000-0000-000000000000';

    private ?Closure $generator = null;

    public function __construct(private readonly OtpLimiter $limiter) {}

    /** Tests only: choose the next codes. Pass null to go back to random codes. */
    public function generateCodeUsing(?callable $generator): void
    {
        if (! app()->runningUnitTests()) {
            throw new \LogicException('Login codes can be chosen only while running tests.');
        }

        $this->generator = $generator === null ? null : $generator(...);
    }

    /**
     * Counts the request, then (only if the identifier is known) issues and sends a code.
     * An unknown identifier gets the same response, with nothing sent.
     *
     * @throws TooManyCodeRequests
     */
    public function request(Identifier $id, string $ip, bool $known): void
    {
        $this->limiter->hit($id, $ip);

        if ($known) {
            $this->issue($id);
        }
    }

    /**
     * Issues and sends a code to a known identifier, without counting a request: the caller has already
     * called OtpLimiter::hit (the API does that before responding and issues after the response is sent).
     */
    public function issue(Identifier $id): void
    {
        if ($id->type === IdentifierType::Phone && ! $this->limiter->takeSmsSlot()) {
            Log::warning('OTP SMS not sent: the daily SMS budget is spent.');

            return;
        }

        $code = $this->newCode();

        DB::transaction(function () use ($id, $code): void {
            LoginCode::query()
                ->where('identifier_type', $id->type)
                ->where('identifier_value', $id->value)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            LoginCode::query()->create([
                'identifier_type' => $id->type,
                'identifier_value' => $id->value,
                'code_hash' => $this->hash($id, $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes($this->int('code_ttl_minutes')),
            ]);
        });

        SendLoginCode::dispatch($id->type, $id->value, $code);
    }

    /** True once per code. Wrong guesses are counted; the code dies at the attempt limit. */
    public function verify(Identifier $id, string $code): bool
    {
        return DB::transaction(function () use ($id, $code): bool {
            $row = LoginCode::query()
                ->where('identifier_type', $id->type)
                ->where('identifier_value', $id->value)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->where('attempts', '<', $this->int('max_attempts'))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $matches = hash_equals($row->code_hash ?? self::DUMMY_HASH, $this->hash($id, $code));

            if ($row === null) {
                // Stand-in for the attempts UPDATE a live code gets, so a miss also writes (to no row).
                LoginCode::query()->whereKey(self::NIL_ID)->increment('attempts');

                return false;
            }

            if (! $matches) {
                $row->increment('attempts');

                return false;
            }

            $row->forceFill(['used_at' => now()])->save();

            return true;
        });
    }

    private function newCode(): string
    {
        $code = $this->generator === null ? sprintf('%06d', random_int(0, 999999)) : ($this->generator)();

        return is_string($code) ? $code : throw new \LogicException('A code generator must return a string.');
    }

    /** Keyed HMAC bound to the identifier: a stolen table cannot be brute-forced without the app key. */
    private function hash(Identifier $id, string $code): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new \RuntimeException('APP_KEY is empty; refusing to hash login codes without a key.');
        }

        return hash_hmac('sha256', "{$id->type->value}|{$id->value}|{$code}", $key);
    }

    private function int(string $name): int
    {
        $value = config("identity.{$name}");

        return is_numeric($value) ? (int) $value : 0;
    }
}
