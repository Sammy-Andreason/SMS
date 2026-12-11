<?php

declare(strict_types=1);

namespace App\Platform\Owner\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\PublicHosts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner sets the school's own domain, which serves its public website (website plan N1, beside the SMS
 * cap), or removes it with null or nothing. What is typed is trimmed and lowercased, and a scheme, a path and a
 * leading `www.` are dropped (a visitor's `www.` is dropped the same way, PublicHosts::schoolFor). Refused: a domain
 * not shaped as a host name (PATTERN, which the CHECK repeats, at most 253 characters, labels of at most 63), a staff
 * host (PublicHosts: listed, or an IP literal; it would take the staff side's place) and another school's domain.
 * Audited in platform_audit_events as `owner.school.website_domain_set`; setting the domain it already has writes
 * nothing.
 */
final readonly class SetWebsiteDomain
{
    /** A lowercase host name of two labels or more (schools.website_domain_check repeats it). */
    public const string PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/';

    private const int MAX_LENGTH = 253;

    private const int MAX_LABEL = 63;

    public function __construct(private AuditWriter $audit) {}

    public function handle(School $school, ?string $domain): void
    {
        EnsurePlatformOwner::authorize();

        $typed = $domain;
        $domain = self::normalize($typed);

        // Only blank input removes the domain: typed text that normalises to nothing (a path, a query, a bare scheme)
        // is a typo, refused rather than clearing a live domain.
        if ($domain === null && trim((string) $typed) !== '') {
            throw new FieldError('domain', 'owner.schools.domain_invalid');
        }

        if ($domain !== null) {
            self::check($domain, $school);
        }

        try {
            DB::transaction(function () use ($school, $domain): void {
                $stored = School::query()->whereKey($school->id)->lockForUpdate()->firstOrFail();
                $before = $stored->website_domain;

                if ($before !== $domain) {
                    $stored->website_domain = $domain;
                    $stored->save();

                    $this->audit->recordPlatform(
                        'owner.school.website_domain_set',
                        $stored->id,
                        before: ['website_domain' => $before],
                        after: ['website_domain' => $domain],
                    );
                }

                $school->setRawAttributes($stored->getAttributes(), sync: true);
            });
        } catch (UniqueConstraintViolationException $e) {
            // Another school took the domain between the check and the save; answer as the check would have.
            if (Violation::is($e, 'schools_website_domain_unique')) {
                throw new FieldError('domain', 'owner.schools.domain_taken');
            }

            throw $e;
        }
    }

    /** The domain as stored: lowercase, with no scheme, path, query or leading `www.`; null for nothing. */
    public static function normalize(?string $typed): ?string
    {
        $domain = strtolower(trim((string) $typed));
        $domain = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain);
        $domain = (string) preg_replace('#[/?\#].*$#s', '', $domain);

        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        return $domain === '' ? null : $domain;
    }

    private static function check(string $domain, School $school): void
    {
        $labels = explode('.', $domain);
        if (preg_match(self::PATTERN, $domain) !== 1 || strlen($domain) > self::MAX_LENGTH
            || max(array_map(strlen(...), $labels)) > self::MAX_LABEL) {
            throw new FieldError('domain', 'owner.schools.domain_invalid');
        }

        if (PublicHosts::isStaffHost($domain)) {
            throw new FieldError('domain', 'owner.schools.domain_staff_host');
        }

        if (School::query()->where('website_domain', $domain)->whereKeyNot($school->id)->exists()) {
            throw new FieldError('domain', 'owner.schools.domain_taken');
        }
    }
}
