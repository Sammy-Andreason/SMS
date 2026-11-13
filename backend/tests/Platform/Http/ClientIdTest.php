<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Http\CreatesWithClientId;
use App\Platform\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
    Sanctum::actingAs(User::factory()->create());
});

it('creates with a client id and returns the same resource on repeat', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $id = (string) Str::uuid7();

    http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['id' => $id, 'name' => 'First'])
        ->assertCreated()
        ->assertExactJson(['data' => ['id' => $id, 'name' => 'First']]);

    // A retry (even with a changed body) returns the stored resource and writes nothing.
    http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['id' => $id, 'name' => 'Retry'])
        ->assertOk()
        ->assertExactJson(['data' => ['id' => $id, 'name' => 'First']]);

    expect(inSchool($a, fn (): int => FixtureParent::query()->count()))->toBe(1);
});

it('answers 409 when the client id belongs to a row the school cannot see', function (): void {
    [$a, $b] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $id = (string) Str::uuid7();
    inSchool($b, fn () => FixtureParent::factory()->create(['name' => 'Other school secret'])->forceFill(['id' => $id])->save());
    inSchool($b, fn () => expect(FixtureParent::query()->whereKey($id)->exists())->toBeTrue());

    $response = http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['id' => $id, 'name' => 'Mine'])
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'resource.id_conflict');

    expect($response->getContent())->not->toContain('Other school secret');
    expect(inSchool($a, fn (): int => FixtureParent::query()->count()))->toBe(0);

    // The failed insert ran in a savepoint: the connection is still usable.
    http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['name' => 'After'])->assertCreated();
});

it('generates the id when none is sent and rejects one that is not UUIDv7', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    $id = http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['name' => 'No id'])->assertCreated()->json('data.id');
    expect($id)->toBeString()->and(Str::isUuid($id, 7))->toBeTrue();

    foreach ([(string) Str::uuid(), 'not-a-uuid', 42] as $bad) {
        http()->postJson("/api/v1/schools/{$a->id}/fixture/things", ['id' => $bad, 'name' => 'Bad'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation.failed')
            ->assertJsonStructure(['errors' => ['id']]);
    }
});

it('refuses a model that is not school-scoped', function (): void {
    $controller = new class
    {
        use CreatesWithClientId;

        public function create(Request $request): JsonResponse
        {
            return $this->createWithClientId($request, User::class, JsonResource::class, function (User $user): void {});
        }
    };

    expect(fn () => $controller->create(Request::create('/', 'POST', ['id' => (string) Str::uuid7()])))
        ->toThrow(LogicException::class, 'BelongsToSchool');
    expect(User::query()->count())->toBe(1); // only the acting user from beforeEach
});
