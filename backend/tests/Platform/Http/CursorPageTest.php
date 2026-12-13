<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Http\CursorPage;
use App\Platform\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\Http\FixtureThingResource;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
    Sanctum::actingAs(User::factory()->create());
});

it('pages by id with next_cursor and stops with null', function (): void {
    [$a, $b] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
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
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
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
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    inSchool($a, fn () => FixtureParent::factory()->count(101)->create());

    $response = http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=500")->assertOk();
    expect($response->json('data'))->toHaveCount(100)
        ->and($response->json('meta.next_cursor'))->toBeString();

    // Default page size is 50.
    expect(http()->getJson("/api/v1/schools/{$a->id}/fixture/things")->json('data'))->toHaveCount(50);
});

it('treats an empty limit as the default and ignores a limit in the body', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    inSchool($a, fn () => FixtureParent::factory()->count(51)->create());

    $empty = http()->getJson("/api/v1/schools/{$a->id}/fixture/things?limit=")->assertOk();
    expect($empty->json('data'))->toHaveCount(50)
        ->and($empty->json('meta.next_cursor'))->toBeString();

    // Only the query string pages: a JSON body limit is not read.
    $body = http()->json('GET', "/api/v1/schools/{$a->id}/fixture/things", ['limit' => 1])->assertOk();
    expect($body->json('data'))->toHaveCount(50);
    http()->json('GET', "/api/v1/schools/{$a->id}/fixture/things", ['limit' => 'junk'])->assertOk();
});

it('pages newest first and the cursor moves to older rows', function (): void {
    [$a, $b] = twoSchools();
    $ids = inSchool($a, fn (): array => FixtureParent::factory()->count(5)->create()->pluck('id')->sortDesc()->values()->all());
    inSchool($b, fn () => FixtureParent::factory()->create());

    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $request = Request::create('/things', 'GET', array_filter(['limit' => '2', 'cursor' => $cursor], is_string(...)));
        $page = inSchool($a, fn (): array => (array) CursorPage::respond(FixtureParent::query(), $request, FixtureThingResource::class, newestFirst: true)->getData(true));

        foreach (is_array($page['data'] ?? null) ? $page['data'] : [] as $row) {
            $seen[] = is_array($row) ? $row['id'] : null;
        }

        $cursor = is_array($page['meta'] ?? null) ? $page['meta']['next_cursor'] : null;
        $pages++;
    } while ($cursor !== null && $pages < 10);

    // Three pages (2, 2, 1), newest (highest UUIDv7) first, then older rows, only school A's.
    expect($pages)->toBe(3)->and($seen)->toBe($ids);
});
