<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Platform\Http\CreatesWithClientId;
use App\Platform\Http\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tests\Fixtures\Models\FixtureParent;

/** Exercises the API conventions on a fixture tenant table until a real module uses them. */
final class FixtureThingController
{
    use CreatesWithClientId;

    public function index(Request $request): JsonResponse
    {
        return CursorPage::respond(FixtureParent::query(), $request, FixtureThingResource::class);
    }

    public function show(FixtureParent $thing): FixtureThingResource
    {
        return new FixtureThingResource($thing);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:100']]);
        $name = $request->string('name')->value();

        return $this->createWithClientId($request, FixtureParent::class, FixtureThingResource::class, function (FixtureParent $thing) use ($name): void {
            $thing->name = $name;
        });
    }
}
