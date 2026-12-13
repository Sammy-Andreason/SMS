<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\Fixtures\Models\FixtureParent;

/**
 * A state-changing, non-create POST behind the `idempotent` middleware (Fixtures::enableIdempotency): each run
 * writes a new row, so a replay that did the work again would show as a second row. While the container holds
 * FAIL, it writes the row and then fails with a 5xx.
 */
final class FixtureStampController
{
    public const string FAIL = 'tests.fixture_stamp_fails';

    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:100']]);

        $thing = new FixtureParent;
        $thing->name = $request->string('name')->value();
        $thing->save();

        if (app()->bound(self::FAIL)) {
            throw new RuntimeException('The fixture stamp failed.');
        }

        return (new FixtureThingResource($thing))->response($request)->setStatusCode(201);
    }
}
