<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Support\GuardianMatch;

/**
 * The guardians an import file's rows stand for, as the commit's SaveGuardian will find them: seeded with this
 * school's guardians that the file's phones, emails and CIDs point at, and growing with the ones earlier rows add.
 * Matching is GuardianMatch's (SaveGuardian's rule); what a match lacks is filled in, as SaveGuardian does, so a
 * later row can match on it. Counts the guardians the rows use, new and reused.
 */
final class GuardianLedger
{
    /** @var array<string, array{phone: string|null, email: string|null, cid_hash: string|null, existing: bool}> by key: a school guardian's id, or "new:N" */
    private array $guardians = [];

    /** @var array<string, array<string, string>> phone|email|cid_hash => value => guardian key */
    private array $byContact = ['phone' => [], 'email' => [], 'cid_hash' => []];

    /** @var array<string, true> the guardian keys some row uses */
    private array $used = [];

    /**
     * @param  array{phone: string|null, email: string|null, cid_hash: string|null}  $contacts
     */
    public function addExisting(string $id, array $contacts): void
    {
        $this->remember($id, $contacts, true);
    }

    /**
     * The guardian a slot's contacts (as stored, null when blank) stand for: its key, or the field the mismatch is
     * on (phone or cid, as GuardianMatch says).
     *
     * @param  array{phone: string|null, email: string|null, cid_hash: string|null}  $given
     * @return array{key: string|null, mismatch: 'phone'|'cid'|null}
     */
    public function resolve(array $given): array
    {
        $candidates = [];
        foreach ($given as $column => $value) {
            $key = $value === null ? null : ($this->byContact[$column][$value] ?? null);
            if ($key !== null) {
                $candidates[$key] = $this->guardians[$key];
            }
        }

        $decision = GuardianMatch::decide($given['phone'], $given['email'], $given['cid_hash'], $candidates);
        if ($decision['mismatch'] !== null) {
            return $decision;
        }

        $key = $decision['key'];
        if ($key === null) {
            $key = 'new:'.count($this->guardians);
            $this->remember($key, $given, false);
        } else {
            $match = $this->guardians[$key];
            $this->remember($key, [
                'phone' => $match['phone'] ?? $given['phone'],
                'email' => $match['email'] ?? $given['email'],
                'cid_hash' => $match['cid_hash'] ?? $given['cid_hash'],
            ], $match['existing']);
        }

        $this->used[$key] = true;

        return ['key' => $key, 'mismatch' => null];
    }

    /**
     * How many of the guardians the rows use are new, and how many the school already has.
     *
     * @return array{guardians_new: int, guardians_reused: int}
     */
    public function counts(): array
    {
        $reused = count(array_filter(array_keys($this->used), fn (string $key): bool => $this->guardians[$key]['existing']));

        return ['guardians_new' => count($this->used) - $reused, 'guardians_reused' => $reused];
    }

    /**
     * @param  array{phone: string|null, email: string|null, cid_hash: string|null}  $contacts
     */
    private function remember(string $key, array $contacts, bool $existing): void
    {
        $this->guardians[$key] = [...$contacts, 'existing' => $existing];

        foreach ($contacts as $column => $value) {
            if ($value !== null) {
                $this->byContact[$column][$value] = $key;
            }
        }
    }
}
