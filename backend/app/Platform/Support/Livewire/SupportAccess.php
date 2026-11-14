<?php

declare(strict_types=1);

namespace App\Platform\Support\Livewire;

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Support\Actions\GrantSupport;
use App\Platform\Support\Actions\RevokeSupport;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Support\SupportActivity;
use App\Platform\Tenancy\SchoolClock;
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
 * events in the grant's time: the changes made, apart from the pages opened). platform.support.manage, re-checked on every request.
 */
#[Layout('ui::layouts.school')]
class SupportAccess extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The grants shown, newest first. */
    private const int GRANTS_SHOWN = 20;

    /** The changes, and separately the pages opened, shown under one grant, newest first. */
    private const int EVENTS_SHOWN = 50;

    public string $hours = '4';

    /** The grant whose revoke confirm is open. Set only by askRevoke. */
    #[Locked]
    public ?string $revokingId = null;

    /** The older grant whose activity is open. Set only by expand. */
    #[Locked]
    public ?string $expandedId = null;

    public function mount(): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);
    }

    public function grant(): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        // Anything but digits is no duration at all; the Action refuses it as it refuses 3 hours.
        $hours = ctype_digit($this->hours) ? (int) $this->hours : 0;

        if ($this->handleFieldErrors(fn (): SupportGrant => app(GrantSupport::class)->handle($hours)) !== null) {
            $this->showSaved(__('support.access.granted', ['duration' => self::durations()[$hours] ?? '']));
        }
    }

    public function askRevoke(string $grantId): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        $this->revokingId = $this->findGrant($grantId)->id;
    }

    /** Shows what was done under an older grant (the latest one's is always shown). */
    public function expand(string $grantId): void
    {
        $this->requirePermission(GrantSupport::PERMISSION);

        $this->expandedId = $this->findGrant($grantId)->id;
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
        return view('support::livewire.support-access', [
            'grants' => $this->rows(),
            'durations' => self::durations(),
        ])->title(__('support.access.title'));
    }

    /**
     * The grants as the page shows them, newest first: status, time window in the school's clock, how much was done,
     * and, for the latest grant and the one expanded, what was done (two queries for those, one for every count).
     *
     * @return list<array{id: string, status: string, tone: string, window: string, active: bool, counts: array{changes: int, requests: int}, open: bool, changes: list<array{id: string, at: string, text: string}>, requests: list<array{id: string, at: string, text: string}>}>
     */
    private function rows(): array
    {
        $grants = SupportGrant::query()->latest('created_at')->latest('id')->limit(self::GRANTS_SHOWN)->get();
        $activity = app(SupportActivity::class);
        $counts = $activity->counts($grants);
        $open = $grants->filter(fn (SupportGrant $grant, int $index): bool => $index === 0 || $grant->id === $this->expandedId)->values();
        $events = $activity->of($open, self::EVENTS_SHOWN);
        $clock = app(SchoolClock::class);

        $time = fn (\DateTimeInterface $at, string $format): string => $clock->local($at)->format($format);
        $rows = [];
        foreach ($grants as $grant) {
            [$status, $tone] = match (true) {
                $grant->isActive() => [(string) __('support.access.active'), 'good'],
                $grant->endedEarly() => [(string) __('support.access.revoked_status'), 'mute'],
                default => [(string) __('support.access.expired'), 'mute'],
            };

            $rows[] = [
                'id' => $grant->id,
                'status' => $status,
                'tone' => $tone,
                'window' => (string) __('support.access.window', ['from' => $time($grant->created_at, 'j M Y H:i'), 'to' => $time($grant->endsAt(), 'j M Y H:i')]),
                'active' => $grant->isActive(),
                'counts' => $counts[$grant->id] ?? ['changes' => 0, 'requests' => 0],
                'open' => isset($events[$grant->id]),
                'changes' => $this->lines($events[$grant->id]['changes'] ?? [], $clock),
                'requests' => $this->lines($events[$grant->id]['requests'] ?? [], $clock),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<AuditEvent>  $events
     * @return list<array{id: string, at: string, text: string}>
     */
    private function lines(array $events, SchoolClock $clock): array
    {
        $lines = [];
        foreach ($events as $event) {
            $lines[] = ['id' => $event->id, 'at' => $clock->local($event->occurred_at)->format('j M Y H:i:s'), 'text' => SupportActivity::label($event)];
        }

        return $lines;
    }

    /** @return array<int, string> hours => label */
    private static function durations(): array
    {
        $durations = [];
        foreach (SupportGrant::DURATIONS as $hours) {
            $durations[$hours] = trans_choice('support.access.hours', $hours, ['hours' => $hours]);
        }

        return $durations;
    }
}
