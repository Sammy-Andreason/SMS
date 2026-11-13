<?php

declare(strict_types=1);

namespace App\Platform\Identity\Livewire;

use App\Platform\Identity\Identifier;
use App\Platform\Identity\KnownBrowsers;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SignIn;
use App\Platform\Identity\StaffSchools;
use App\Platform\Identity\TooManyCodeRequests;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/login` and `/s/{slug}/login`: the staff web's passwordless sign-in, on the same path as the API
 * (SignIn): the same counters, the after-response request-code, the same verify counter, onVerified, and the
 * new-device and first-sign-in notices. Known and unknown identifiers get the same answer at the same speed.
 *
 * The code is a method argument (verify), never a property: it is not in the snapshot, the URL or flashed input.
 */
#[Layout('ui::layouts.guest')]
final class OtpLogin extends Component
{
    public string $identifier = '';

    public bool $codeSent = false;

    /** The slug of the school whose own login page this is, if any (public already; only its name and logo show). */
    #[Locked]
    public ?string $schoolSlug = null;

    public function mount(?string $schoolSlug = null): void
    {
        if ($schoolSlug !== null) {
            $this->schoolSlug = $schoolSlug;
            $this->school() ?? abort(404);
        }
    }

    public function requestCode(): void
    {
        $this->resetErrorBag();
        $id = $this->parsedIdentifier();

        if ($id === null) {
            return;
        }

        try {
            app(SignIn::class)->requestCode($id, (string) request()->ip());
        } catch (TooManyCodeRequests) {
            $this->addError('identifier', __('auth.too_many_requests'));

            return;
        }

        $this->codeSent = true;
    }

    public function verify(string $code = ''): void
    {
        $this->resetErrorBag();
        $id = $this->parsedIdentifier();

        if ($id === null) {
            return;
        }

        $browsers = app(KnownBrowsers::class);

        try {
            $user = mb_strlen($code) > SignIn::MAX_CODE_LENGTH ? null : app(SignIn::class)->verifyForWeb(
                $id,
                trim($code),
                (string) request()->ip(),
                fn (User $user): bool => $browsers->knows($user),
            );
        } catch (TooManyCodeRequests) {
            $this->addError('code', __('auth.too_many_requests'));

            return;
        }

        if ($user === null) {
            $this->addError('code', __('auth.invalid_code'));

            return;
        }

        Auth::guard('web')->login($user);
        session()->regenerate();
        $browsers->remember($user);

        $this->redirect($this->destination($user));
    }

    /** Back to step one, to use another email or number. */
    public function startAgain(): void
    {
        $this->codeSent = false;
        $this->resetErrorBag();
    }

    public function render(): View
    {
        $school = $this->school();

        return view('identity::livewire.otp-login', ['school' => $school])
            ->title($school === null ? __('identity.web.sign_in_title') : __('identity.web.school_sign_in_title', ['school' => $school->name]));
    }

    /** This page's school, while it is active. */
    private function school(): ?School
    {
        return $this->schoolSlug === null ? null : School::query()->where('slug', $this->schoolSlug)->where('is_active', true)->first();
    }

    private function parsedIdentifier(): ?Identifier
    {
        $id = mb_strlen($this->identifier) > Identifier::MAX_RAW_LENGTH ? null : Identifier::parse($this->identifier);

        if ($id === null) {
            $this->addError('identifier', __('auth.identifier_invalid'));
        }

        return $id;
    }

    /**
     * A platform owner goes to the owner area; from a school's own login page, to that school if they are staff
     * there; otherwise to their one staff school, the chooser for several, or the not-linked page.
     */
    private function destination(User $user): string
    {
        if ($user->is_platform_owner) {
            return url('/owner');
        }

        $schools = app(StaffSchools::class)->for($user);

        foreach ($schools as $school) {
            if ($school->slug === $this->schoolSlug) {
                return route('school.home', ['school' => $school]);
            }
        }

        return match (count($schools)) {
            0 => route('not-linked'),
            1 => route('school.home', ['school' => $schools[0]]),
            default => route('schools'),
        };
    }
}
