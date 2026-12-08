<?php

declare(strict_types=1);

namespace App\Platform\Approvals\Livewire;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/approvals` (plan M5, E5; design 6.3): one place for everything waiting for the signed-in user's decision. Each queue
 * they may decide (ApprovalQueues: of a module that is on, whose permission they hold) with how many wait in it, never
 * their own, and a link to the module's own page, where each document is shown and decided. Not found for a user with
 * no queue. Read only. approvals.view.
 */
#[Layout('ui::layouts.school')]
final class Inbox extends Component
{
    use RequiresPermission;

    /** Its route's name: the shell's "Approvals (n)" leads here. */
    public const string ROUTE = 'approvals.inbox';

    public function mount(): void
    {
        $this->requirePermission(PermissionRegistry::APPROVALS_VIEW);
        abort_if(app(ApprovalQueues::class)->items(self::access()) === [], 404);
    }

    private static function access(): AccessContext
    {
        return AccessContext::current() ?? abort(403);
    }

    public function render(): View
    {
        $this->requirePermission(PermissionRegistry::APPROVALS_VIEW);

        return view('approvals::livewire.inbox', ['queues' => app(ApprovalQueues::class)->items(self::access())])->title(__('approvals.title'));
    }
}
