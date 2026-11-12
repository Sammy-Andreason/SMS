<?php

declare(strict_types=1);

use App\Platform\Identity\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
    Sanctum::actingAs(User::factory()->create());
});

it('pages by id with next_cursor and stops with null', function (): void {
    [$a, $b] = twoSchools();
    $ids = inSchool($a, fn (): array => FixtureParent::factory()->count(5)->create()->pluck('id')->sort()->values()->all());
    inSchool($b, fn () => FixtureParent::factory()->create());

    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=2".(is_string($cursor) ? '&cursor='.urlencode($cursor) : ''))
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name']], 'meta' => ['next_cursor']]);

        $page = $response->json('data');
        expect($page)->toBeArray();
        foreach (is_array($page) ? $page : [] as $row) {
            $seen[] = is_array($row) ? $row['id'] : null;
        }

        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    // Three pages (2, 2, 1), in id order, only school A's rows; the cursor is opaque (not the raw id).
    expect($pages)->toBe(3)->and($seen)->toBe($ids);
});

it('makes the cursor opaque and rejects a tampered one', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => FixtureParent::factory()->count(3)->create());

    $cursor = http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=1")->json('meta.next_cursor');
    expect($cursor)->toBeString();
    expect(is_string($cursor) && Str::isUuid($cursor))->toBeFalse();

    http()->getJson("/api/v1/schools/{$a->id}/fixture/things?cursor=not-a-cursor")
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed')
        ->assertJsonStructure(['errors' => ['cursor']]);
    http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=0")
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['limit']]);
});

it('caps limit at 100', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => FixtureParent::factory()->count(101)->create());

    $response = http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=500")->assertOk();
    expect($response->json('data'))->toHaveCount(100)
        ->and($response->json('meta.next_cursor'))->toBeString();

    // Default page size is 50.
    expect(http()->getJson("/api/v1/schools/{$a->id}/fixture/things")->json('data'))->toHaveCount(50);
});
