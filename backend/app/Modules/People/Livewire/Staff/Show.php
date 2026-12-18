<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\DownloadStaffDocument;
use App\Modules\People\Actions\VoidStaffDocument;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\Models\StaffPosition;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/staff/{staff}`: a staff member's record to read, for anyone who may view staff (a manager also gets Edit).
 * Details (staff number, contacts, roles, employment type, joined, whether they work during student breaks, the contract and probation end with "in N days"
 * within 30 days of it, ruling T64), Qualifications, Position (the one in force, and its history newest first, P3)
 * and Bank account (P3), and Documents (P4). The CID shows in full only to people.staff.private holders; others see the mask and its last
 * four characters (T5), or the mask alone for a CID of four or fewer (T63). The bank account shows to
 * people.staff.private holders only, as the bank and the account's last four digits; to anyone else the section is not
 * there at all. Documents, too, are people.staff.private's alone: the standing ones, newest first, each with its
 * kind, title, expiry (marked once past the school's today) and the day it was uploaded; Download mints the file's
 * short-lived link only when it is pressed, after the permission check (nothing is minted as the page is drawn), and
 * the download is audited (T92); Void asks a reason (the kit's void dialog) and hides it (VoidStaffDocument, T12).
 * Nothing private is component state: each render reads the record. Dates read as everywhere else, "1 Mar 2027"
 * (browser test M10); a detail with nothing recorded says so rather than being left out (M13).
 *
 * People is core and names no feature module's route, so there is no link to Leave here (T54).
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use HandlesFieldErrors, OpensFiles, RequiresPermission, VoidsFromDialog;

    /** The mask shown before a CID's last four characters. */
    public const string MASK = '•••••••';

    /** The mask shown before a bank account's last four digits. */
    public const string ACCOUNT_MASK = '••••';

    /** An end date this many days away or fewer shows how many days are left. */
    public const int SOON_DAYS = 30;

    #[Locked]
    public string $recordId = '';

    /** This request's staff row (not state: private). */
    private ?Staff $loaded = null;

    public function boot(): void
    {
        // Every request, not only the first: the access is resolved per request.
        $this->requirePermission('people.staff.view');
    }

    public function mount(Staff $staff): void
    {
        $this->recordId = $staff->id;
        $this->loaded = $staff;
    }

    /**
     * Downloads one of this staff member's documents: its link is minted now, for people.staff.private only, and the
     * download audited (DownloadStaffDocument, T92). A voided one is refused in words above the page (M3).
     */
    public function download(string $id): void
    {
        $this->requirePermission('people.staff.private');
        $document = $this->document($id);

        $file = $this->handleFieldErrors(fn (): StoredFile => app(DownloadStaffDocument::class)->handle($document), fields: $this->voidFields());
        if ($file !== null) {
            $this->openFile($file);
        }
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission('people.staff.private');
    }

    /** The page voids a document, never itself. */
    protected function mayAskVoid(): bool
    {
        return false;
    }

    protected function mayAskVoidOf(string $about): bool
    {
        $this->document($about);

        return true;
    }

    protected function voidWith(string $reason): string
    {
        $document = $this->document((string) $this->asked('void'));
        app(VoidStaffDocument::class)->handle($document, $reason);

        return (string) __('people.staff.document.voided', ['title' => $document->title]);
    }

    /**
     * The Action's refusals about the document show above the page.
     *
     * @return array<string, string>
     */
    protected function voidFields(): array
    {
        return ['document' => 'formError'];
    }

    /**
     * This staff member's document $id, voided or not; a 404 for any other (another's, not an id). A voided one is the
     * Actions' to refuse in words, for a page drawn before the void (phase review M3).
     */
    private function document(string $id): StaffDocument
    {
        return (Str::isUuid($id) ? StaffDocument::query()->whereKey($id)->where('staff_id', $this->recordId)->first() : null)
            ?? abort(404);
    }

    /**
     * The CID as the viewer may see it: in full to a people.staff.private holder, else masked; null when none.
     */
    public static function shownCid(?string $cid, bool $private): ?string
    {
        if ($cid === null || $cid === '') {
            return null;
        }

        if ($private) {
            return $cid;
        }

        return mb_strlen($cid) > 4 ? self::MASK.mb_substr($cid, -4) : self::MASK;
    }

    /**
     * An end date as shown: the date, and how far away it is when that is today or within SOON_DAYS days.
     */
    public static function shownEnd(Carbon $endsOn, CarbonImmutable $today): string
    {
        $date = $endsOn->toDateString();
        // From the two dates as written, each at midnight UTC: whole days, whatever the zones.
        $days = (int) CarbonImmutable::parse($today->toDateString(), 'UTC')->diffInDays(CarbonImmutable::parse($date, 'UTC'), false);
        $shown = $endsOn->format(Column::DATE_FORMAT);

        if ($days < 0 || $days > self::SOON_DAYS) {
            return $shown;
        }

        return (string) __('people.staff.ends_on_soon', ['date' => $shown, 'when' => trans_choice('people.staff.ends_in', $days, ['days' => $days])]);
    }

    /**
     * The Details rows, by label, each with its value or "Nothing recorded" (browser test M13).
     *
     * @return list<array{label: string, value: ?string}>
     */
    private function details(Staff $staff): array
    {
        $today = app(SchoolClock::class)->today();
        // Where each role comes in the school's order, as the staff list shows them.
        $position = app(SchoolRoles::class)->all()->values()->mapWithKeys(fn (SchoolRole $role, int $at): array => [$role->id => $at])->all();
        $roles = $staff->roles()->with('schoolRole')->get()
            ->sortBy(fn (StaffRole $held): int => $position[$held->role_id] ?? PHP_INT_MAX)
            ->map(fn (StaffRole $held): string => $held->schoolRole->name ?? '')
            ->implode(', ');

        $rows = [
            'people.staff.staff_no' => $staff->staff_no,
            'people.staff.cid' => self::shownCid($staff->cid, $this->may('people.staff.private')),
            'people.staff.email' => $staff->email,
            'people.staff.phone' => $staff->phone,
            'people.staff.roles' => $roles,
            'people.staff.employment_type_label' => $staff->employment_type?->label(),
            'people.staff.joined_on' => $staff->joined_on?->format(Column::DATE_FORMAT),
            'people.staff.works_during_breaks' => (string) __($staff->works_during_breaks ? 'people.staff.works_during_breaks.yes' : 'people.staff.works_during_breaks.no'),
            'people.staff.contract_ends_on' => $staff->contract_ends_on === null ? null : self::shownEnd($staff->contract_ends_on, $today),
            'people.staff.probation_ends_on' => $staff->probation_ends_on === null ? null : self::shownEnd($staff->probation_ends_on, $today),
        ];

        $shown = [];
        foreach ($rows as $label => $value) {
            $shown[] = ['label' => (string) __($label), 'value' => $value === null || $value === '' ? null : $value];
        }

        return $shown;
    }

    /**
     * Every position, newest first, and which is in force.
     *
     * @return array{current: ?string, rows: list<array{id: string, title: string, department: ?string, from: string}>}
     */
    private static function positions(Staff $staff): array
    {
        $current = $staff->currentPosition();
        $rows = array_values($staff->positions()->orderByDesc('effective_from')->get()
            ->map(fn (StaffPosition $row): array => ['id' => $row->id, 'title' => $row->title, 'department' => $row->department, 'from' => $row->effective_from->format(Column::DATE_FORMAT)])
            ->all());

        return ['current' => $current?->id, 'rows' => $rows];
    }

    /**
     * Every bank account as shown (the bank and the last four only), newest first, and which is in force.
     *
     * @return array{current: ?string, rows: list<array{id: string, bank: string, account: string, from: string}>}
     */
    private static function bankAccounts(Staff $staff): array
    {
        $current = $staff->currentBankAccount();
        $rows = array_values($staff->bankAccounts()->orderByDesc('effective_from')->get(['id', 'bank', 'account_last4', 'effective_from'])
            ->map(fn (StaffBankAccount $row): array => [
                'id' => $row->id,
                'bank' => $row->bank->label(),
                'account' => self::ACCOUNT_MASK.' '.$row->account_last4,
                'from' => $row->effective_from->format(Column::DATE_FORMAT),
            ])
            ->all());

        return ['current' => $current?->id, 'rows' => $rows];
    }

    /**
     * The documents that stand, newest first, as shown.
     *
     * @return list<array{id: string, kind: string, title: string, expires: ?string, expired: bool, uploaded: string}>
     */
    private static function documents(Staff $staff): array
    {
        $clock = app(SchoolClock::class);
        $today = $clock->today()->toDateString();

        return array_values($staff->documents()->whereNull('voided_at')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (StaffDocument $row): array => [
                'id' => $row->id,
                'kind' => $row->kind->label(),
                'title' => $row->title,
                'expires' => $row->expires_on?->format(Column::DATE_FORMAT),
                'expired' => $row->expires_on !== null && $row->expires_on->toDateString() < $today,
                'uploaded' => $clock->local($row->created_at)->format(Column::DATE_FORMAT),
            ])
            ->all());
    }

    private function record(): Staff
    {
        return $this->loaded ??= Staff::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $staff = $this->record();
        $school = app(CurrentSchool::class)->require();
        $manage = $this->may('people.staff.manage');
        $private = $this->may('people.staff.private');

        return view('people::livewire.staff-show', [
            'staff' => $staff,
            'details' => $this->details($staff),
            'positions' => self::positions($staff),
            // Nothing of the account to anyone without people.staff.private, not even that there is one.
            'bankAccounts' => $private ? self::bankAccounts($staff) : null,
            // The same for documents: not read, not listed, no Add.
            'documents' => $private ? self::documents($staff) : null,
            'documentUrl' => $private ? route('people.staff.document', ['school' => $school, 'staff' => $staff]) : null,
            'editUrl' => $manage ? route('people.staff.edit', ['school' => $school, 'staff' => $staff]) : null,
            'positionUrl' => $manage ? route('people.staff.position', ['school' => $school, 'staff' => $staff]) : null,
            'bankUrl' => $manage && $private ? route('people.staff.bank', ['school' => $school, 'staff' => $staff]) : null,
            'backUrl' => route('people.staff', ['school' => $school]),
        ])->title($staff->name);
    }
}
