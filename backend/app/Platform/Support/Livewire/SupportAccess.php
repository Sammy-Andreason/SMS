<?php

declare(strict_types=1);

namespace App\Platform\Support\Livewire;

use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Support\Actions\GrantSupport;
use App\Platform\Support\Actions\RevokeSupport;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/support`: a school admin lets the platform owner in as support for 1, 4 or 24 hours, ends a grant early
 * (behind a confirm), and sees the current and past grants with what was done under each (the via = support audit
 * events in the grant's time). platform.support.manage, re-checked on every request.
 */
#[Layout('ui::layouts.school')]
class SupportAccess extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The grants shown, newest first. */
    private const int GRANTS_SHOWN = 20;

    /** The requests shown under one grant, newest first. */
    private const int EVENTS_SHOWN = 50;

    public string $hours = '4';

    /** The grant whose revoke confirm is open. Set only by askRevoke. */
    #[Locked]
    public ?string $revokingId = null;

    public function mount(): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);
    }

    public function grant(): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        if ($this->handleFieldErrors(fn (): SupportGrant => app(GrantSupport::class)->handle($this->hours)) !== null) {
            $this->showSaved(__('support.access.granted', ['duration' => self::durations()[(int) $this->hours] ?? '']));
        }
    }

    public function askRevoke(string $grantId): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        $this->revokingId = $this->findGrant($grantId)->id;
    }

    public function cancelRevoke(): void
    {
        $this->revokingId = null;
    }

    public function revoke(): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        if ($this->revokingId === null) {
            return;
        }

        app(RevokeSupport::class)->handle($this->findGrant($this->revokingId));
        $this->revokingId = null;
        $this->showSaved(__('support.access.revoked'));
    }

    private function findGrant(string $grantId): SupportGrant
    {
        abort_unless(Str::isUuid($grantId), 404);

        return SupportGrant::query()->whereKey($grantId)->firstOrFail();
    }

    public function render(): View
    {
        $grants = SupportGrant::query()->latest('created_at')->latest('id')->limit(self::GRANTS_SHOWN)->get();

        $events = [];
        foreach ($grants as $grant) {
            $events[$grant->id] = AuditEvent::query()
                ->where('via', AuditVia::Support)
                ->whereBetween('occurred_at', [$grant->created_at, $grant->endsAt()])
                ->latest('occurred_at')->latest('id')
                ->limit(self::EVENTS_SHOWN)
                ->get();
        }

        return view('support::livewire.support-access', [
            'grants' => $grants,
            'events' => $events,
            'durations' => self::durations(),
            // Times are shown in the school's own timezone.
            'timezone' => app(CurrentSchool::class)->require()->timezone,
        ])->title(__('support.access.title'));
    }

    /** @return array<int, string> hours => label */
    private static function durations(): array
    {
        $durations = [];
        foreach (SupportGrant::DURATIONS as $hours) {
            $durations[$hours] = (string) __($hours === 1 ? 'support.access.hours_one' : 'support.access.hours_many', ['hours' => $hours]);
        }

        return $durations;
    }
}
