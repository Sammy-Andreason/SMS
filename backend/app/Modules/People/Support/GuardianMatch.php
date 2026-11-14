<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

/**
 * "One guardian per phone, per email and per CID within a school" (O8, O22) as one decision, for SaveGuardian and
 * the import's check of a file: given a slot's phone, email and CID blind index (null when blank) and the
 * guardians any of them already belong to, which one is the same person, or which field disagrees.
 *
 * phone: the phone and the email belong to two guardians, or the match has another phone or email. cid: the CID
 * belongs to another guardian than the phone or email does, or the match has another CID. Pure: the callers find
 * the candidates (SaveGuardian under a lock; the import from what it read and what earlier rows add).
 */
final class GuardianMatch
{
    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, array{phone: string|null, email: string|null, cid_hash: string|null}>  $candidates  every guardian with one of the given values
     * @return array{key: TKey|null, mismatch: 'phone'|'cid'|null} key null and mismatch null: a new guardian
     */
    public static function decide(?string $phone, ?string $email, ?string $cidHash, array $candidates): array
    {
        $by = ['phone' => null, 'email' => null, 'cid_hash' => null];
        $given = ['phone' => $phone, 'email' => $email, 'cid_hash' => $cidHash];

        foreach ($given as $column => $value) {
            if ($value === null) {
                continue;
            }
            foreach ($candidates as $key => $candidate) {
                if ($candidate[$column] === $value) {
                    $by[$column] = $key;
                    break;
                }
            }
        }

        if ($by['phone'] !== null && $by['email'] !== null && $by['phone'] !== $by['email']) {
            return ['key' => null, 'mismatch' => 'phone'];
        }

        $byContact = $by['phone'] ?? $by['email'];
        if ($by['cid_hash'] !== null && $byContact !== null && $by['cid_hash'] !== $byContact) {
            return ['key' => null, 'mismatch' => 'cid'];
        }

        $key = $byContact ?? $by['cid_hash'];
        if ($key === null) {
            return ['key' => null, 'mismatch' => null];
        }

        $match = $candidates[$key];
        foreach (['phone' => 'phone', 'email' => 'phone', 'cid_hash' => 'cid'] as $column => $field) {
            if ($given[$column] !== null && $match[$column] !== null && $match[$column] !== $given[$column]) {
                return ['key' => null, 'mismatch' => $field];
            }
        }

        return ['key' => $key, 'mismatch' => null];
    }
}
