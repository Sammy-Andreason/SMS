<?php

declare(strict_types=1);

use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Http\ThrowsReadyResponse;

beforeEach(function (): void {
    // Throwaway routes inside the v1 middleware stack, one per kind of failure (not school routes).
    Route::middleware('api')->prefix('api/v1/problem-probe')->group(function (): void {
        Route::get('forbidden', fn () => throw new AuthorizationException('secret reason'));
        Route::get('conflict', fn () => throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT));
        Route::get('field', fn () => throw new FieldError('roles', 'auth.identifier_invalid'));
        Route::get('boom', fn () => throw new RuntimeException('secret internals'));
        // Route::run() catches it from an action itself; thrown from middleware it reaches the exception handler.
        Route::get('ready-response', fn () => 'not reached')->middleware(ThrowsReadyResponse::class);
    });
});

/**
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed>
 */
function problemOf(TestResponse $response, int $status, string $code): array
{
    $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json');

    /** @var array<string, mixed> $body */
    $body = $response->json();

    expect($body)->toMatchArray([
        'type' => 'about:blank',
        'title' => Response::$statusTexts[$status],
        'status' => $status,
        'code' => $code,
        'detail' => __($code),
    ]);

    return $body;
}

it('renders a validation error as problem+json with code validation.failed', function (): void {
    $body = problemOf(http()->postJson('/api/v1/auth/request-code', []), 422, 'validation.failed');

    expect($body['errors'])->toBeArray()->toHaveKey('identifier');
});

it('renders an unknown route as resource.not_found', function (): void {
    $body = problemOf(http()->getJson('/api/v1/nowhere'), 404, 'resource.not_found');

    expect($body)->not->toHaveKey('errors');
    // Even without Accept: application/json.
    problemOf(http()->get('/api/v1/nowhere'), 404, 'resource.not_found');
});

it('renders 405, 401, 403, 409, a FieldError and an unhandled 500 as problems', function (): void {
    problemOf(http()->getJson('/api/v1/auth/request-code'), 405, 'request.method_not_allowed');
    problemOf(http()->postJson('/api/v1/auth/logout'), 401, 'auth.unauthenticated');

    $forbidden = problemOf(http()->getJson('/api/v1/problem-probe/forbidden'), 403, 'school.forbidden');
    expect(json_encode($forbidden))->not->toContain('secret reason');

    problemOf(http()->getJson('/api/v1/problem-probe/conflict'), 409, 'resource.id_conflict');

    $field = problemOf(http()->getJson('/api/v1/problem-probe/field'), 422, 'validation.failed');
    expect($field['errors'])->toBe(['roles' => [__('auth.identifier_invalid')]]);

    // APP_DEBUG is on in tests: still a generic problem with no message, file or trace.
    $boom = problemOf(http()->getJson('/api/v1/problem-probe/boom'), 500, 'server.error');
    expect(array_keys($boom))->toBe(['type', 'title', 'status', 'code', 'detail'])
        ->and(json_encode($boom))->not->toContain('secret internals');
});

it('builds problems only from ProblemCodes', function (): void {
    expect(fn () => new Problem(400, 'made.up'))->toThrow(LogicException::class);
});

it('has an English translation for every problem code', function (): void {
    $json = file_get_contents(lang_path('en.json'));
    /** @var array<string, string> $translations */
    $translations = json_decode(is_string($json) ? $json : '{}', true);

    expect(ProblemCodes::ALL)->not->toBeEmpty();

    foreach (ProblemCodes::ALL as $code) {
        expect($translations)->toHaveKey($code);
        expect($translations[$code] !== '' && $translations[$code] !== $code)->toBeTrue();
    }
});

it('passes an HttpResponseException\'s own response through untouched', function (): void {
    http()->getJson('/api/v1/problem-probe/ready-response')
        ->assertStatus(418)
        ->assertHeader('X-Probe', 'kept')
        ->assertContent('I am a teapot');
});

it('words the detail by another key when given one, under the same code', function (): void {
    $plain = json_decode((string) (new Problem(409, ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER, replace: ['date' => '9 Nov 2026']))->toResponse()->getContent(), true);
    $own = json_decode((string) (new Problem(409, ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER, extra: ['first_used_on' => '2026-11-09'], replace: ['date' => '9 Nov 2026'], detailKey: 'fees.duplicate_journal_number_own'))->toResponse()->getContent(), true);

    expect($plain)->toMatchArray(['code' => 'fees.duplicate_journal_number', 'detail' => __('fees.duplicate_journal_number', ['date' => '9 Nov 2026'])])
        ->and($own)->toMatchArray(['code' => 'fees.duplicate_journal_number', 'detail' => __('fees.duplicate_journal_number_own'), 'first_used_on' => '2026-11-09']);
});
