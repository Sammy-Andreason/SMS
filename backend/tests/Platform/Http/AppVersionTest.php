<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Mail::fake();
    config(['mobile.min_version' => '1.4.0']);
});

/**
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function requestCodeWith(array $headers): TestResponse
{
    return http()->withHeaders($headers)->postJson('/api/v1/auth/request-code', ['identifier' => 'nobody@example.com']);
}

it('answers 426 with min_version when X-App-Version is too old', function (string $version): void {
    requestCodeWith(['X-App-Version' => $version])
        ->assertStatus(426)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'app.upgrade_required')
        ->assertJsonPath('detail', __('app.upgrade_required'))
        ->assertJsonPath('min_version', '1.4.0');
})->with(['1.3.9', '0.9.0', '1.4.0-beta.1', '1.3.99+200']);

it('allows a current version and a missing header', function (string $version): void {
    requestCodeWith($version === 'none' ? [] : ['X-App-Version' => $version])->assertStatus(202);
})->with(['none', '1.4.0', '1.4.0+45', '1.10.0', '2.0.0', '1.4.1-rc.1']);

it('rejects a malformed X-App-Version with 422 validation.failed', function (string $version): void {
    requestCodeWith(['X-App-Version' => $version])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed')
        ->assertJsonPath('errors.X-App-Version.0', __('app.version_malformed'));
})->with(['1.4', 'v1.4.0', '1.x.0', '01.4.0', 'latest', '']);

it('applies to every /api/v1 route', function (): void {
    http()->withHeaders(['X-App-Version' => '1.0.0'])->postJson('/api/v1/auth/logout')->assertStatus(426);
    http()->withHeaders(['X-App-Version' => '1.0.0'])->postJson('/api/v1/auth/verify-code', [])->assertStatus(426);
});
