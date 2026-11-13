<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Good\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Never queried: it only gives the canaries in Bad a model to import and (in source text) to write.
 *
 * @property string $name
 */
class Thing extends Model
{
    protected $guarded = [];
}
