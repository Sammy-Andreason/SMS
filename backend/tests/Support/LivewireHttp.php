<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives Livewire the way the browser does: a real page GET, then real POSTs to the update endpoint. Only these
 * requests run Livewire's persistent middleware (Livewire::test() skips it), so the tenancy tests use this.
 */
final class LivewireHttp
{
    /**
     * The snapshot of the first component on a rendered page, as the JSON string the browser sends back.
     *
     * @param  TestResponse<Response>  $page
     */
    public static function snapshot(TestResponse $page): string
    {
        $page->assertOk();

        if (preg_match('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $found) !== 1) {
            throw new LogicException('The page has no Livewire component.');
        }

        return html_entity_decode($found[1], ENT_QUOTES | ENT_HTML5);
    }

    /**
     * One update request for one component: property updates, then a method call. Each request starts with
     * Livewire's per-request state flushed, as a new PHP request would.
     *
     * @param  list<mixed>  $params
     * @param  array<string, mixed>  $updates
     * @return TestResponse<Response>
     */
    public static function call(string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
    {
        Livewire::flushState();

        $uri = app(HandleRequests::class)->getUpdateUri();

        // withCredentials: the browser sends its cookies with Livewire's fetch (a test JSON request would not).
        return http()->withCredentials()->withHeaders(['X-Livewire' => '1'])->postJson(is_string($uri) ? $uri : throw new LogicException('No Livewire update route.'), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) $updates,
                'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
            ]],
        ]);
    }

    /**
     * One update request carrying several components, as Livewire batches them: each entry is a snapshot and one
     * method call on it.
     *
     * @param  list<array{snapshot: string, method: string, params: list<mixed>}>  $components
     * @return TestResponse<Response>
     */
    public static function callMany(array $components): TestResponse
    {
        Livewire::flushState();

        $uri = app(HandleRequests::class)->getUpdateUri();

        return http()->withCredentials()->withHeaders(['X-Livewire' => '1'])->postJson(is_string($uri) ? $uri : throw new LogicException('No Livewire update route.'), [
            'components' => array_map(fn (array $component): array => [
                'snapshot' => $component['snapshot'],
                'updates' => (object) [],
                'calls' => [['path' => '', 'method' => $component['method'], 'params' => $component['params']]],
            ], $components),
        ]);
    }

    /**
     * The snapshot an update answered with, for the next call.
     *
     * @param  TestResponse<Response>  $response
     */
    public static function nextSnapshot(TestResponse $response): string
    {
        $snapshot = $response->json('components.0.snapshot');

        return is_string($snapshot) ? $snapshot : throw new LogicException('The update returned no snapshot.');
    }

    /** The snapshot with its memo path replaced, keeping the checksum (which no longer matches). */
    public static function withPath(string $snapshot, string $path): string
    {
        $data = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data) || ! is_array($data['memo'] ?? null)) {
            throw new LogicException('Not a snapshot.');
        }

        $data['memo']['path'] = $path;

        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
