<?php

declare(strict_types=1);

use App\Modules\Website\Site\SiteAssets;

/*
 * SiteAssets (followups M9, WR108): a public site's own file linked with a version from its content, so a returning
 * visitor fetches it again once it changes; a file that is not there is linked without one rather than failing the page.
 */

it('versions a site file by its content, and links a missing one without a version', function (): void {
    $hash = substr((string) hash_file('xxh3', public_path('website-assets/css/styles.css')), 0, 12);

    expect(SiteAssets::url('css/styles.css'))->toBe(asset('website-assets/css/styles.css').'?v='.$hash)
        ->and($hash)->toMatch('/^[0-9a-f]{12}$/')
        ->and(SiteAssets::url('css/no-such-file.css'))->toBe(asset('website-assets/css/no-such-file.css'));
});
