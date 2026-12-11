<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Violation;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Makes the row of every page the school has none for yet (website plan W9), with empty text, never published: run by
 * the Pages list and by LoadStartingContent (W12), which fills the rows. An empty row is no content
 * (Queries\WebsiteContent::isEmpty). Two at once is safe: a row another request made first is left as it is. Needs
 * website.manage.
 */
final readonly class EnsurePages
{
    /** The unique index on the school and the page. */
    private const string KEY_INDEX = 'website_pages_school_id_key_unique';

    public function __construct(private CurrentSchool $current) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $have = WebsitePage::query()->get()->map(fn (WebsitePage $page): string => $page->key->value)->all();
        foreach (PageKey::cases() as $key) {
            if (in_array($key->value, $have, true)) {
                continue;
            }

            try {
                // Its own savepoint: a row another request made in the meantime refuses this one, and nothing else.
                DB::transaction(fn () => WebsitePage::query()->create(['key' => $key, 'published' => PageSchema::blank($key)]));
            } catch (QueryException $e) {
                if (! Violation::is($e, self::KEY_INDEX)) {
                    throw $e;
                }
            }
        }
    }
}
