<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\Auth;

/**
 * What the staff web's 403 and 404 pages show around their message (Stage 2 browser test M20): the school's name and a
 * link to its home only when the viewer's access in it is resolved (so a page refused at the school's door, an unknown
 * slug or one they are not staff in, names nothing), and the home link only when they may open it; and always a way
 * back, to their schools, or to sign in for a guest.
 */
final readonly class ErrorPage
{
    public function __construct(private CurrentSchool $current) {}

    /** @return array{school: string|null, homeUrl: string|null, backUrl: string, backLabel: string} */
    public function links(): array
    {
        $access = AccessContext::current();
        $school = $access === null ? null : $this->current->get();
        $signedIn = Auth::check();

        return [
            'school' => $school?->name,
            'homeUrl' => $access !== null && $school !== null && $access->can(PermissionRegistry::HOME_VIEW) ? route('school.home', ['school' => $school]) : null,
            'backUrl' => $signedIn ? route('schools') : route('login'),
            'backLabel' => (string) __($signedIn ? 'ui.error.your_schools' : 'ui.error.sign_in'),
        ];
    }
}
