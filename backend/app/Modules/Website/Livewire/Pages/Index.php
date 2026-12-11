<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Pages;

use App\Modules\Website\Actions\EnsurePages;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/website/pages`: the pages of the school's website whose text staff edit (website plan W9), in the site's order,
 * each with its state (not published yet, published, or with a draft) and a link to its form. Opening it makes the row
 * of any page the school has none for yet (EnsurePages: empty text, never published). website.manage.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission;

    public function mount(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        app(EnsurePages::class)->handle();
    }

    public function render(): View
    {
        $order = array_map(fn (PageKey $key): string => $key->value, PageKey::cases());

        return view('website::livewire.pages.index', [
            'pages' => WebsitePage::query()->get()->sortBy(fn (WebsitePage $page): int => (int) array_search($page->key->value, $order, true))->values(),
            'school' => app(CurrentSchool::class)->require(),
        ])->title(__('website.pages.title'));
    }
}
