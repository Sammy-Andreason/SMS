<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Support\CidHasher;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/**
 * A CID (or passport) number that is never stored in clear (ARCHITECTURE 3.10): `cid` is a virtual attribute whose
 * setter writes `cid_encrypted` (Laravel's encryption; the model casts it `encrypted`) and `cid_hash` (CidHasher's
 * blind index, for duplicates). The model hides both columns; Auditable always redacts all three names.
 *
 * @phpstan-require-extends Model
 */
trait HasEncryptedCid
{
    /** Whether $cid is this record's own CID (by blind index, without decrypting). */
    public function cidIs(#[SensitiveParameter] string $cid): bool
    {
        return CidHasher::hash($cid) === $this->getAttribute('cid_hash');
    }

    /** Whether another record of the current school holds $cid. */
    public function cidTakenByAnother(#[SensitiveParameter] string $cid): bool
    {
        return static::query()->where('cid_hash', CidHasher::hash($cid))->whereKeyNot($this->getKey())->exists();
    }

    /**
     * @return Attribute<string|null, string|null>
     */
    protected function cid(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                $cid = $this->getAttribute('cid_encrypted');

                return is_string($cid) ? $cid : null;
            },
            set: function (#[SensitiveParameter] ?string $cid): array {
                $cid = $cid === null ? '' : CidHasher::normalize($cid);

                if ($cid === '') {
                    return ['cid_encrypted' => null, 'cid_hash' => null];
                }

                // Hash first: with no key it throws before anything is set.
                $hash = CidHasher::hash($cid);

                // An Attribute setter's array bypasses casts, so encrypt as the encrypted cast would.
                return ['cid_hash' => $hash, 'cid_encrypted' => $this->castAttributeAsEncryptedString('cid_encrypted', $cid)];
            },
        );
    }
}
