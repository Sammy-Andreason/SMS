<?php

declare(strict_types=1);

namespace App\Platform\Owner\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Owner\Contracts\FirstAdminCreator;
use App\Platform\Owner\FirstAdminFieldError;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The platform owner opens a new school with its first school admin. The school is built unsaved with its id,
 * then made current (CurrentSchool::run, outside any transaction) so the admin's staff record is written in it
 * under row-level security; the school row, the admin (FirstAdminCreator, bound by People) and the
 * `owner.school.created` platform audit event commit together or not at all. It never creates a user: the admin
 * signs in by proving the email given here (or the phone, where SMS is on).
 *
 * Refusals are FieldErrors on name, slug, timezone, admin_name, admin_email or admin_phone, before anything stays
 * written. Only a signed-in platform owner may call it.
 */
final readonly class CreateSchool
{
    /** A slug is lowercase words of letters and digits joined by single hyphens (it is the school's web address). */
    private const string SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private const int MAX_SLUG = 63;

    public function __construct(
        private CurrentSchool $current,
        private FirstAdminCreator $firstAdmin,
        private AuditWriter $audit,
    ) {}

    public function handle(string $name, string $slug, string $timezone, string $adminName, ?string $adminEmail, ?string $adminPhone): School
    {
        EnsurePlatformOwner::authorize();

        $name = FieldInput::text($name, new FieldError('name', 'owner.school.name_invalid')) ?? throw new FieldError('name', 'owner.school.name_required');
        $slug = self::slug($slug);
        $timezone = self::timezone($timezone);
        $adminName = FieldInput::text($adminName, new FieldError('admin_name', 'people.staff.name_invalid')) ?? throw new FieldError('admin_name', 'owner.school.admin_name_required');

        if (trim($adminEmail ?? '') === '' && (trim($adminPhone ?? '') === '' || ! SmsSwitch::on())) {
            throw new FieldError('admin_email', 'owner.school.admin_contact_required');
        }

        if (self::slugTaken($slug)) {
            throw new FieldError('slug', 'owner.school.slug_taken');
        }

        $school = new School(['name' => $name, 'slug' => $slug, 'timezone' => $timezone, 'is_active' => true]);
        $school->id = (string) Str::uuid7();

        try {
            return $this->current->run($school, fn (): School => DB::transaction(function () use ($school, $adminName, $adminEmail, $adminPhone): School {
                $school->save();

                try {
                    $this->firstAdmin->create($adminName, $adminEmail, $adminPhone);
                } catch (FieldError $e) {
                    throw FirstAdminFieldError::from($e);
                }

                $this->audit->recordPlatform('owner.school.created', $school->id, after: [
                    'name' => $school->name, 'slug' => $school->slug, 'timezone' => $school->timezone,
                ]);

                return $school;
            }));
        } catch (UniqueConstraintViolationException $e) {
            // Another request took the slug between the check and the insert; answer as the check would have. Known
            // by the constraint, or, should it ever be renamed, by the key Postgres names (`Key (slug)=...`).
            if (Violation::is($e, 'schools_slug_unique') || str_contains($e->getMessage(), 'Key (slug)=')) {
                throw new FieldError('slug', 'owner.school.slug_taken');
            }

            throw $e;
        }
    }

    private static function slugTaken(string $slug): bool
    {
        return School::query()->where('slug', $slug)->exists();
    }

    private static function slug(string $slug): string
    {
        $slug = trim($slug);

        if ($slug === '') {
            throw new FieldError('slug', 'owner.school.slug_required');
        }

        if (mb_strlen($slug) > self::MAX_SLUG || preg_match(self::SLUG, $slug) !== 1) {
            throw new FieldError('slug', 'owner.school.slug_invalid');
        }

        return $slug;
    }

    /**
     * A valid IANA zone only: the school's calendar (SchoolClock) and the owner panel's monthly SMS count
     * (owner_usage_counts reads `now() at time zone schools.timezone`) both fail on anything else.
     */
    private static function timezone(string $timezone): string
    {
        $timezone = trim($timezone);

        return in_array($timezone, DateTimeZone::listIdentifiers(), true) ? $timezone : throw new FieldError('timezone', 'owner.school.timezone_invalid');
    }
}
