<?php

declare(strict_types=1);

namespace App\Platform\Http;

/**
 * Every machine-readable `code` an API problem may carry. The app branches on these, never on text, so a
 * code never changes meaning once shipped. Each code is also the translation key of its `detail`.
 */
final class ProblemCodes
{
    public const string AUTH_INVALID_CODE = 'auth.invalid_code';

    public const string AUTH_TOO_MANY_REQUESTS = 'auth.too_many_requests';

    public const string AUTH_UNAUTHENTICATED = 'auth.unauthenticated';

    public const string APP_UPGRADE_REQUIRED = 'app.upgrade_required';

    public const string SCHOOL_FORBIDDEN = 'school.forbidden';

    public const string RESOURCE_NOT_FOUND = 'resource.not_found';

    public const string RESOURCE_ID_CONFLICT = 'resource.id_conflict';

    public const string VALIDATION_FAILED = 'validation.failed';

    public const string REQUEST_METHOD_NOT_ALLOWED = 'request.method_not_allowed';

    /** A state-changing POST without a usable Idempotency-Key header (1 to 100 visible ASCII characters). */
    public const string REQUEST_IDEMPOTENCY_KEY_MISSING = 'request.idempotency_key_missing';

    /** The Idempotency-Key was already used by this user in this school for a different request. */
    public const string REQUEST_IDEMPOTENCY_KEY_REUSED = 'request.idempotency_key_reused';

    /** Any other 4xx the platform does not name more precisely. */
    public const string REQUEST_REJECTED = 'request.rejected';

    /** Any 5xx; the detail is generic and never carries the exception. */
    public const string SERVER_ERROR = 'server.error';

    public const array ALL = [
        self::AUTH_INVALID_CODE,
        self::AUTH_TOO_MANY_REQUESTS,
        self::AUTH_UNAUTHENTICATED,
        self::APP_UPGRADE_REQUIRED,
        self::SCHOOL_FORBIDDEN,
        self::RESOURCE_NOT_FOUND,
        self::RESOURCE_ID_CONFLICT,
        self::VALIDATION_FAILED,
        self::REQUEST_METHOD_NOT_ALLOWED,
        self::REQUEST_IDEMPOTENCY_KEY_MISSING,
        self::REQUEST_IDEMPOTENCY_KEY_REUSED,
        self::REQUEST_REJECTED,
        self::SERVER_ERROR,
    ];
}
