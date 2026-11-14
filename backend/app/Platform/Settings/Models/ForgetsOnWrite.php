<?php

declare(strict_types=1);

namespace App\Platform\Settings\Models;

use App\Platform\Settings\RequestMemo;
use Illuminate\Database\Eloquent\Model;

/**
 * For a model a request-scoped reader remembers (Settings, SchoolModules): every save or delete of it, a factory's
 * too, makes that reader forget, if this request has built one.
 *
 * @phpstan-require-extends Model
 */
trait ForgetsOnWrite
{
    /** @return class-string<RequestMemo> */
    abstract protected static function rememberedBy(): string;

    public static function bootForgetsOnWrite(): void
    {
        $forget = function (): void {
            $reader = static::rememberedBy();

            $memo = app()->resolved($reader) ? app()->make($reader) : null;

            if ($memo instanceof RequestMemo) {
                $memo->forget();
            }
        };

        static::saved($forget);
        static::deleted($forget);
    }
}
