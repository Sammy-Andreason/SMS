<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Contracts\MoneyLines;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The Ledger's MoneyLines with every call written down (F3a fix round 1: what a matcher run reads), and an optional
 * hook run before each on() call (to make one bank's run fail). install() binds it for the rest of the test.
 */
final class MoneyLinesSpy implements MoneyLines
{
    /** @var list<array{string, ?string, string}> on() calls: account id, from, to */
    public array $on = [];

    /** @var list<int> byIds() calls: how many ids */
    public array $byIds = [];

    /** @param  (Closure(string): void)|null  $beforeOn */
    private function __construct(private MoneyLines $real, private ?Closure $beforeOn) {}

    /** @param  (Closure(string): void)|null  $beforeOn */
    public static function install(?Closure $beforeOn = null): self
    {
        $spy = new self(app(MoneyLines::class), $beforeOn);
        app()->instance(MoneyLines::class, $spy);

        return $spy;
    }

    public function on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $this->on[] = [$accountId, $from?->toDateString(), $to->toDateString()];
        if ($this->beforeOn !== null) {
            ($this->beforeOn)($accountId);
        }

        return $this->real->on($accountId, $from, $to);
    }

    public function byIds(array $lineIds): array
    {
        $this->byIds[] = count($lineIds);

        return $this->real->byIds($lineIds);
    }
}
