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

    /** Longest email accepted: the RFC 5321 limit for an address. */
    public const int MAX_EMAIL_LENGTH = 254;

    /** Longest raw input a sign-in form passes to parse(); anything longer is refused before parsing. */
    public const int MAX_RAW_LENGTH = 300;

    public static function parse(string $raw): ?Identifier
    {
        $raw = trim($raw);

        if (str_contains($raw, '@')) {
            $email = self::normalizeEmail($raw);

            return $email === null ? null : new self(IdentifierType::Email, $email);
        }

        $phone = Phone::normalize($raw);

        return $phone === null ? null : new self(IdentifierType::Phone, $phone);
    }

    /**
     * The one way an email is normalised, for sign-in and for every school record (the Save actions, the import):
     * trimmed and lowercase, or null when it is not a valid address of at most MAX_EMAIL_LENGTH. It must agree
     * with the database CHECK on the contact columns, or a stored contact could never be matched. Phones have
     * Phone::normalize.
     */
    public static function normalizeEmail(string $raw): ?string
    {
        $email = mb_strtolower(trim($raw));

        return strlen($email) > self::MAX_EMAIL_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }
}
