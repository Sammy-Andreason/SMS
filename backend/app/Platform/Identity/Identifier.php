<?php

declare(strict_types=1);

namespace App\Platform\Identity;

/** A normalised email address or E.164 phone number: the thing a person proves with a code. */
final class Identifier
{
    public function __construct(
        public readonly IdentifierType $type,
        public readonly string $value,
    ) {}

    /** Longest email accepted, so limiter cache keys (cache prefix + "otp:id:email:" + email + ":15m:timer") stay inside the cache table's varchar(255). */
    public const int MAX_EMAIL_LENGTH = 150;

    public static function parse(string $raw): ?Identifier
    {
        $raw = trim($raw);

        if (str_contains($raw, '@')) {
            $email = mb_strtolower($raw);

            return strlen($email) > self::MAX_EMAIL_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false
                ? null
                : new self(IdentifierType::Email, $email);
        }

        $phone = Phone::normalize($raw);

        return $phone === null ? null : new self(IdentifierType::Phone, $phone);
    }
}
