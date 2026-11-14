<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Support\CidHasher;
use App\Platform\Http\FieldError;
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
    /**
     * Whether $cid is already this record's own (so saving it again should be skipped: re-encrypting would audit
     * a change). Throws $taken when another record of the school holds it. Only the current school's rows are
     * compared.
     */
    public function keepsCid(#[SensitiveParameter] string $cid, FieldError $taken): bool
    {
        $hash = CidHasher::hash($cid);

        if ($hash === $this->getAttribute('cid_hash')) {
            return true;
        }

        if (static::query()->where('cid_hash', $hash)->whereKeyNot($this->getKey())->exists()) {
            throw $taken;
        }

        return false;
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
