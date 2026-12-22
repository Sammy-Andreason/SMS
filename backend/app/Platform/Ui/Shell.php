<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Contracts\StaffNames;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\StaffSchools;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolLogo;
use Illuminate\Http\Request;
use LogicException;

/**
 * Builds the shell for a school web page, inside SetSchoolTenant: the current school, the navigation the access
 * permits, the person's name from this school's own staff record (never users.display_name, which may come from
 * another school), and whether they are staff anywhere else (for "Switch school").
 */
final readonly class Shell
{
    public function __construct(
        private CurrentSchool $current,
        private Navigation $navigation,
        private StaffNames $names,
        private StaffSchools $staffSchools,
        private Request $request,
        private ApprovalsCount $approvalsCount,
    ) {}

    public function current(): ShellView
    {
        $school = $this->current->require();
        $access = AccessContext::current();
        $user = $this->request->user();

        if (! $access instanceof AccessContext || ! $user instanceof User || $access->userId !== $user->id) {
            throw new LogicException('The school shell renders only inside SetSchoolTenant.');
        }

        $items = [];
        foreach ($this->navigation->for($access) as $item) {
            $items[] = [
                // The approvals entry says how many wait (ApprovalQueues, counted once per request), and listens for a new count.
                'label' => $item->route === Inbox::ROUTE ? $this->approvalsCount->label($access) : (string) __($item->labelKey),
                'counts' => $item->route === Inbox::ROUTE,
                'url' => $item->url($school),
                'icon' => $item->icon,
                'active' => $this->request->routeIs(...$item->active),
                'group' => $item->group,
            ];
        }

        $person = $this->personName($access);

        return new ShellView(
            school: $school,
            logoUrl: SchoolLogo::url($school),
            schoolInitials: self::initials($school->name),
            items: $items,
            personName: $person,
            personInitials: self::initials($person),
            canSwitchSchool: $this->staffSchools->hasOtherThan($user, $school),
            ownerAreaUrl: $access->isSupportOnly() ? route('owner.schools') : null,
        );
    }

    private function personName(AccessContext $access): string
    {
        $name = $access->staffId === null ? null : $this->names->nameOf($access->staffId);

        if ($name !== null && $name !== '') {
            return $name;
        }

        return $access->has(Role::Support) ? __('ui.shell.support') : __('ui.shell.signed_in');
    }

    private static function initials(string $name): string
    {
        $letters = '';

        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $word) {
            if ($word !== '' && mb_strlen($letters) < 2) {
                $letters .= mb_strtoupper(mb_substr($word, 0, 1));
            }
        }

        return $letters;
    }
}
