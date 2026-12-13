<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An API action annotated by the convention, for OpenApiSpecTest (its route is registered by the test only). */
#[Group('Fixture')]
final class FixtureProblemController
{
    /**
     * Approve a fixture thing.
     *
     * @throws Problem 409 request.idempotency_key_reused
     * @throws Problem 409 resource.id_conflict
     * @throws Problem 400 request.idempotency_key_missing
     */
    #[HeaderParameter('Idempotency-Key', 'One key per attempt; a retry sends the same key.', required: true, type: 'string')]
    public function approve(Request $request): JsonResponse
    {
        $request->validate(['note' => ['required', 'string', 'max:100']]);

        if ($request->boolean('clash')) {
            throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
        }

        return new JsonResponse(['ok' => true]);
    }
}
