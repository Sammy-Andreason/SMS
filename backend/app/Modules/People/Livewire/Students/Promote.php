<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\CopySectionsForPromotion;
use App\Modules\People\Actions\PromoteYear;
use App\Modules\People\Models\Student;
use App\Modules\People\PromotionResult;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/promotion`: moving a year's students into the next year, in steps:
 *  1. the year being closed, the next year and the day the students join it (PromoteYear::checkYears, checkJoinDay);
 *  2. copying this year's sections into the next (CopySectionsForPromotion), if they are not there yet;
 *  3. each section mapped to a next-year section (by default the next class's section of the same name; the top
 *     class maps to none, so its students are not promoted);
 *  4. the exceptions (repeaters) ticked among those who would be promoted;
 *  5. the count confirmed, with who would be skipped and why (PromoteYear::preview);
 *  6. the run (PromoteYear, one transaction), whose outcome stays on the page: the count, the skipped with the
 *     reason, and those kept back.
 * Every Next runs the Action's own checks (preview), so a refusal shows under its field, and the run checks again.
 */
#[Layout('ui::layouts.school')]
class Promote extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public const array STEPS = ['years', 'sections', 'map', 'exceptions', 'confirm', 'done'];

    /** Each step's title and intro, as literal keys (so the language-file check sees them). */
    private const array STEP_LABELS = [
        'years' => ['people.promotion.step.years', 'people.promotion.step_intro.years'],
        'sections' => ['people.promotion.step.sections', 'people.promotion.step_intro.sections'],
        'map' => ['people.promotion.step.map', 'people.promotion.step_intro.map'],
        'exceptions' => ['people.promotion.step.exceptions', 'people.promotion.step_intro.exceptions'],
        'confirm' => ['people.promotion.step.confirm', 'people.promotion.step_intro.confirm'],
        'done' => ['people.promotion.step.done', 'people.promotion.step_intro.done'],
    ];

    /** The Action's fields this screen calls otherwise. */
    private const array FIELDS = ['from' => 'fromYear', 'to' => 'toYear', 'on' => 'joinOn'];

    /** An index of STEPS, moved only by next(), back() and save(). */
    #[Locked]
    public int $step = 0;

    public string $fromYear = '';

    public string $toYear = '';

    /** The day the promoted students join the next year (not `$on`: that is Livewire's own `$wire.on()`). */
    public string $joinOn = '';

    /** @var array<string, mixed> from-section id => to-section id ('' for not promoted); PromoteYear checks each */
    public array $map = [];

    /** @var list<string> the students kept back (repeaters) */
    public array $except = [];

    /** The years the map was made for ("from|to"), so going back to change them makes it again. */
    #[Locked]
    public string $mappedFor = '';

    /** How many sections the last copy created (shown on the sections step). */
    #[Locked]
    public ?int $copied = null;

    /** @var array{promoted: int, skipped: list<array{name: string, reason: string}>, kept: list<string>}|null the run's outcome */
    #[Locked]
    public ?array $outcome = null;

    public function mount(): void
    {
        $this->requirePermission('people.enrolment.promote');

        $from = AcademicYear::query()->where('status', AcademicYearStatus::Current)->first();
        $this->fromYear = $from->id ?? '';
        $this->toYear = $from === null ? '' : (self::yearAfter($from)->id ?? '');
        $this->joinOn = $this->defaultDay();
    }

    public function updatedFromYear(): void
    {
        $from = $this->yearOf($this->fromYear);
        $this->toYear = $from === null ? '' : (self::yearAfter($from)->id ?? '');
        $this->joinOn = $this->defaultDay();
    }

    public function updatedToYear(): void
    {
        $this->joinOn = $this->defaultDay();
    }

    public function next(): void
    {
        $this->requirePermission('people.enrolment.promote');

        $passed = $this->handleFieldErrors(function (): bool {
            if ($this->step === 0) {
                [$from, $to, $on] = $this->years();
                PromoteYear::checkYears($from, $to);
                PromoteYear::checkJoinDay($to, $on);
            } elseif ($this->step >= 2) {
                $this->preview($this->step >= 3);
            }

            return true;
        }, fields: self::FIELDS);

        if ($passed !== true || $this->step >= 4) {
            return;
        }

        $this->step++;

        if ($this->step === 2 && $this->mappedFor !== $this->fromYear.'|'.$this->toYear) {
            $this->map = $this->suggestedMap();
            $this->except = [];
            $this->mappedFor = $this->fromYear.'|'.$this->toYear;
        }
    }

    public function back(): void
    {
        if ($this->step > 0 && $this->step < 5) {
            $this->step--;
            $this->resetErrorBag();
        }
    }

    /** Step 2: copies the year's sections into the next year (only a later year that is not closed). */
    public function copySections(): void
    {
        $this->requirePermission('people.enrolment.promote');
        $this->requirePermission('school.class.manage');

        $this->copied = $this->handleFieldErrors(function (): int {
            [$from, $to] = $this->years();

            return app(CopySectionsForPromotion::class)->handle($from, $to);
        }, fields: self::FIELDS);

        // New sections: the map is suggested again on the way to it, so they are offered as targets.
        if ($this->copied !== null && $this->copied > 0) {
            $this->mappedFor = '';
        }
    }

    /** Step 5: runs the promotion; the outcome stays on the page. */
    public function save(): void
    {
        $this->requirePermission('people.enrolment.promote');

        if ($this->step !== 4) {
            return;
        }

        try {
            [$from, $to, $on] = $this->years();
            $result = app(PromoteYear::class)->handle($from, $to, $this->chosenMap(), $this->except, $on);
        } catch (FieldError $e) {
            $this->handleFieldErrors(fn () => throw $e, fields: self::FIELDS);
            // Back to the step that owns the refused field.
            $this->step = $e->field === 'map' ? 2 : 0;

            return;
        }

        $this->resetErrorBag();
        $this->outcome = [
            'promoted' => $result->count(),
            'skipped' => $this->skippedRows($result),
            'kept' => array_values($this->namesOf($this->except)),
        ];
        $this->step = 5;
    }

    public function render(): View
    {
        $key = self::STEPS[$this->step];
        $data = [
            'steps' => self::STEPS,
            'current' => $key,
            'stepLabels' => array_map(fn (array $keys): string => (string) __($keys[0]), self::STEP_LABELS),
            'stepIntro' => (string) __(self::STEP_LABELS[$key][1]),
            'fromYears' => AcademicYear::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'toYears' => AcademicYear::query()->open()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'fromSections' => [],
            'toSections' => [],
            'candidates' => [],
            'preview' => null,
        ];

        if (in_array($key, ['sections', 'map'], true)) {
            $data['fromSections'] = self::sectionLabels($this->fromYear);
            $data['toSections'] = self::sectionLabels($this->toYear);
        }

        if ($key === 'exceptions') {
            $data['candidates'] = $this->candidates();
        }

        if ($key === 'confirm') {
            $preview = $this->previewOrNull(true);
            $data['preview'] = $preview === null ? null : ['count' => $preview->count(), 'skipped' => $this->skippedRows($preview), 'kept' => array_values($this->namesOf($this->except))];
        }

        return view('people::livewire.promotion', $data)->title(__('people.promotion.title'));
    }

    /**
     * The chosen years and day, or a FieldError on the field that is missing.
     *
     * @return array{AcademicYear, AcademicYear, CarbonImmutable}
     */
    private function years(): array
    {
        $from = $this->yearOf($this->fromYear) ?? throw new FieldError('from', 'people.promotion.from_required');
        $to = $this->yearOf($this->toYear) ?? throw new FieldError('to', 'people.promotion.to_required');
        $on = FieldInput::date($this->joinOn, new FieldError('on', 'people.promotion.date_invalid'))
            ?? throw new FieldError('on', 'people.promotion.date_invalid');

        return [$from, $to, CarbonImmutable::parse($on)];
    }

    private function yearOf(string $id): ?AcademicYear
    {
        return Str::isUuid($id) ? AcademicYear::query()->whereKey($id)->first() : null;
    }

    /** The earliest year that starts after $from ends and is not closed. */
    private static function yearAfter(AcademicYear $from): ?AcademicYear
    {
        return AcademicYear::query()->open()->where('starts_on', '>', $from->ends_on->toDateString())->orderBy('starts_on')->first();
    }

    /** Today when it falls in the next year, else that year's first day (owner ruling: an explicit date, today by default). */
    private function defaultDay(): string
    {
        $to = $this->yearOf($this->toYear);
        $today = app(SchoolClock::class)->today()->toDateString();

        if ($to === null) {
            return '';
        }

        // Not clamp(): a day past the year's end falls back to its first day too.
        return $to->contains($today) ? $today : $to->starts_on->toDateString();
    }

    /** @return array<string, mixed> the map's chosen pairs (the sections left out are not promoted) */
    private function chosenMap(): array
    {
        return array_filter($this->map, fn (mixed $to): bool => $to !== '' && $to !== null);
    }

    private function preview(bool $withExceptions): PromotionResult
    {
        [$from, $to, $on] = $this->years();

        return app(PromoteYear::class)->preview($from, $to, $this->chosenMap(), $withExceptions ? $this->except : [], $on);
    }

    private function previewOrNull(bool $withExceptions): ?PromotionResult
    {
        try {
            return $this->preview($withExceptions);
        } catch (FieldError) {
            return null;
        }
    }

    /**
     * Each active section of the year being closed to the next class's section of the same name in the next year.
     *
     * @return array<string, string>
     */
    private function suggestedMap(): array
    {
        $classes = SchoolClass::query()->active()->orderBy('position')->orderBy('name')->get()->values();
        $nextClass = [];
        foreach ($classes as $index => $class) {
            $nextClass[$class->id] = $classes->get($index + 1)?->id;
        }

        $targets = [];
        foreach (self::sections($this->toYear) as $section) {
            $targets[$section->class_id."\0".$section->name] = $section->id;
        }

        $map = [];
        foreach (self::sections($this->fromYear) as $section) {
            $next = $nextClass[$section->class_id] ?? null;
            $map[$section->id] = $next === null ? '' : ($targets[$next."\0".$section->name] ?? '');
        }

        return $map;
    }

    /** @return Collection<int, Section> a year's active sections, in the classes' order, then by name */
    private static function sections(string $yearId): Collection
    {
        if (! Str::isUuid($yearId)) {
            return new Collection;
        }

        return Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)->with('schoolClass')->get()
            ->sortBy(fn (Section $section): string => sprintf('%08d|%s|%s', $section->schoolClass->position ?? 0, $section->schoolClass->name ?? '', $section->name))
            ->values();
    }

    /** @return array<string, string> a year's active sections, id => "V · A" */
    private static function sectionLabels(string $yearId): array
    {
        $labels = [];
        foreach (self::sections($yearId) as $section) {
            $labels[$section->id] = ($section->schoolClass->name ?? '').' · '.$section->name;
        }

        return $labels;
    }

    /** @return array<string, string> the students who would be promoted, id => "Name (no) → VI · A" */
    private function candidates(): array
    {
        $preview = $this->previewOrNull(false);
        if ($preview === null) {
            return [];
        }

        $targets = self::sectionLabels($this->toYear);
        $names = $this->namesOf(array_keys($preview->promoted));
        $options = [];
        foreach ($preview->promoted as $studentId => $sectionId) {
            $options[$studentId] = __('people.promotion.candidate', ['name' => $names[$studentId] ?? '', 'section' => $targets[$sectionId] ?? '']);
        }

        return $options;
    }

    /** @return list<array{name: string, reason: string}> */
    private function skippedRows(PromotionResult $result): array
    {
        $names = $this->namesOf(array_keys($result->skipped));
        $rows = [];
        foreach ($result->skipped as $studentId => $reason) {
            $rows[] = ['name' => $names[$studentId] ?? '', 'reason' => (string) __($reason->labelKey())];
        }

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<string, string> student id => "First Last (admission no)", by name
     */
    private function namesOf(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

        return Student::query()->whereIn('id', $ids)->orderBy('first_name')->orderBy('last_name')->get()
            ->mapWithKeys(fn (Student $student): array => [$student->id => trim($student->first_name.' '.$student->last_name).($student->admission_no === '' ? '' : ' ('.$student->admission_no.')')])
            ->all();
    }
}
