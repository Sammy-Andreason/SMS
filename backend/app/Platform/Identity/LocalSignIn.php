<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;

/**
 * Local development only (owner's ruling 2026-12-09): a one-time link that signs an existing user into the staff web
 * without a login code, so an agent can run a browser test without reading codes. `dev:sign-in-link` makes the
 * link; the route that opens it is registered only in the local environment (routes/web.php), and refuses itself
 * anywhere else. The link is a temporary signed URL, valid for MINUTES, and single use (a nonce kept in the cache).
 *
 * Who may sign in is what the sign-in page allows: an identifier a code would be sent to (SignIn::wouldSendCode).
 * Opening the link then does what a verified code does on the web (OtpLogin::verify): binds the user's records,
 * signs them in, regenerates the session, remembers the browser, and goes to the same landing page. It sends no
 * sign-in notice (a local sign-in is not a real one) and writes a log line marking it as local.
 */
final readonly class LocalSignIn
{
    public const string ROUTE = 'local.sign-in';

    /** The local-only route file, loaded by routes/web.php in the local environment only. */
    public const string ROUTES = __DIR__.'/Routes/local.php';

    public const int MINUTES = 15;

    private const string NONCE_KEY = 'local-sign-in:';

    public function __construct(
        private Application $app,
        private Cache $cache,
        private SignIn $signIn,
        private ContactDirectory $directory,
        private IdentityBinder $binder,
        private StaffSchools $schools,
        private KnownBrowsers $browsers,
    ) {}

    public function allowed(): bool
    {
        return $this->app->environment('local');
    }

    /**
     * The link for $email, landing in $school (a slug or an id) if given, or null when that person may not sign in
     * (there). With a school, the email must be on a login-eligible staff record of that active school.
     */
    public function link(string $email, ?string $school = null): ?string
    {
        if (! $this->allowed()) {
            throw new LogicException('A local sign-in link is made in the local environment only.');
        }

        $id = $this->emailOf($email);
        $target = $school === null ? null : $this->school($school);

        if ($id === null || ! $this->signIn->wouldSendCode($id) || ($school !== null && ($target === null || ! $this->isStaffRecordIn($id, $target)))) {
            return null;
        }

        $nonce = Str::random(40);
        $expires = now()->addMinutes(self::MINUTES);
        $this->cache->put(self::NONCE_KEY.$nonce, true, $expires);

        return URL::temporarySignedRoute(self::ROUTE, $expires, array_filter([
            'email' => $id->value,
            'school' => $target?->id,
            'nonce' => $nonce,
        ]));
    }

    /**
     * Opens a link whose signature the route has checked: spends its nonce, then signs the user in and gives where
     * to go. Null when the link was used before, or the person may no longer sign in (there).
     */
    public function open(Request $request): ?string
    {
        $nonce = $request->query('nonce');

        if (! is_string($nonce) || $this->cache->pull(self::NONCE_KEY.$nonce) !== true) {
            return null;
        }

        $email = $request->query('email');
        $id = is_string($email) ? $this->emailOf($email) : null;

        if ($id === null || ! $this->signIn->wouldSendCode($id)) {
            return null;
        }

        $schoolId = $request->query('school');
        $school = is_string($schoolId) ? School::query()->whereKey($schoolId)->where('is_active', true)->first() : null;

        if (is_string($schoolId) && $school === null) {
            return null;
        }

        // Outside any transaction, as SignIn calls it: it switches school per match.
        $user = $this->binder->onVerified($id);

        if ($school !== null && ! $this->opensSchool($user, $school)) {
            return null;
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->browsers->remember($user);
        Log::notice('Local sign-in: signed in through a dev:sign-in-link link, without a login code.', ['user_id' => $user->id]);

        return $this->schools->landingFor($user, $school?->slug);
    }

    private function emailOf(string $raw): ?Identifier
    {
        $id = mb_strlen($raw) > Identifier::MAX_RAW_LENGTH ? null : Identifier::parse($raw);

        return $id?->type === IdentifierType::Email ? $id : null;
    }

    private function school(string $slugOrId): ?School
    {
        $query = School::query()->where('is_active', true);

        return Str::isUuid($slugOrId)
            ? $query->where(fn ($q) => $q->whereKey($slugOrId)->orWhere('slug', $slugOrId))->first()
            : $query->where('slug', $slugOrId)->first();
    }

    private function isStaffRecordIn(Identifier $id, School $school): bool
    {
        foreach ($this->directory->matches($id) as $match) {
            if ($match['school_id'] === $school->id && $match['kind'] === SubjectKind::Staff) {
                return true;
            }
        }

        return false;
    }

    private function opensSchool(User $user, School $school): bool
    {
        foreach ($this->schools->for($user) as $open) {
            if ($open->id === $school->id) {
                return true;
            }
        }

        return false;
    }
}
