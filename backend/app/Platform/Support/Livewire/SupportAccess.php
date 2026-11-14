<?php

declare(strict_types=1);

namespace App\Platform\Support\Livewire;

use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Support\Actions\GrantSupport;
use App\Platform\Support\Actions\RevokeSupport;
use App\Platform\Support\AuditSupportRequests;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/support`: a school admin lets the platform owner in as support for 1, 4 or 24 hours, ends a grant early
 * (behind a confirm), and sees the current and past grants with what was done under each (the via = support audit
 * events in the grant's time: the changes made, apart from the pages opened). platform.support.manage, re-checked on every request.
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

        $activity = $this->activityOf($grants);

        return view('support::livewire.support-access', [
            'grants' => $grants,
            'activity' => $activity,
            'durations' => self::durations(),
            // Times are shown in the school's own timezone.
            'timezone' => app(CurrentSchool::class)->require()->timezone,
        ])->title(__('support.access.title'));
    }

    /**
     * What was done under each grant, from one query over the shown grants' whole span: the changes support made
     * (audit events of any other action) apart from the pages it opened (support.request), newest first, at most
     * EVENTS_SHOWN of each per grant.
     *
     * @param  Collection<int, SupportGrant>  $grants
     * @return array<string, array{changes: list<AuditEvent>, requests: list<AuditEvent>}> grant id => its events
     */
    private function activityOf(Collection $grants): array
    {
        /** @var array<string, list<AuditEvent>> $changes */
        $changes = [];
        /** @var array<string, list<AuditEvent>> $requests */
        $requests = [];

        if ($grants->isNotEmpty()) {
            $from = $grants->min(fn (SupportGrant $grant): int => $grant->created_at->getTimestamp());
            $to = $grants->max(fn (SupportGrant $grant): int => $grant->endsAt()->getTimestamp());

            $events = AuditEvent::query()
                ->where('via', AuditVia::Support)
                ->whereBetween('occurred_at', [Carbon::createFromTimestamp((int) $from), Carbon::createFromTimestamp((int) $to)])
                ->latest('occurred_at')->latest('id')
                ->limit(self::GRANTS_SHOWN * self::EVENTS_SHOWN * 2)
                ->get();

            foreach ($events as $event) {
                $grant = $grants->first(fn (SupportGrant $grant): bool => $event->occurred_at->between($grant->created_at, $grant->endsAt()));
                if ($grant === null) {
                    continue;
                }

                if ($event->action === AuditSupportRequests::ACTION) {
                    $requests[$grant->id] ??= [];
                    if (count($requests[$grant->id]) < self::EVENTS_SHOWN) {
                        $requests[$grant->id][] = $event;
                    }
                } else {
                    $changes[$grant->id] ??= [];
                    if (count($changes[$grant->id]) < self::EVENTS_SHOWN) {
                        $changes[$grant->id][] = $event;
                    }
                }
            }
        }

        $activity = [];
        foreach ($grants as $grant) {
            $activity[$grant->id] = ['changes' => $changes[$grant->id] ?? [], 'requests' => $requests[$grant->id] ?? []];
        }

        return $activity;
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
