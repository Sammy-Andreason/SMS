<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Actions\CopySectionsForPromotion;
use App\Modules\People\Actions\PromoteYear;
use App\Modules\People\Models\Student;
use App\Modules\People\PromotionResult;
use App\Modules\People\PromotionSkip;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\SchoolModules;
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

    /** @var array{count: int, skipped: list<array{name: string, reason: string, enrolUrl: string|null}>, kept: list<array{name: string, enrolUrl: string|null}>}|null the run's outcome (summarise()) */
    #[Locked]
    public ?array $outcome = null;

    /** @var array<int, PromotionResult> this request's previews, by with (1) or without (0) the exceptions (not state: private) */
    private array $previewed = [];

    /** @var array<string, Collection<int, Section>> this request's sections(), by year (not state: private) */
    private array $sectionsOf = [];

    public function mount(): void
    {
        $this->requirePermission('people.enrolment.promote');
        $this->pickDefaults(AcademicYear::current());
    }

    public function updatedFromYear(): void
    {
        $this->pickDefaults($this->yearOf($this->fromYear));
    }

    public function updatedToYear(): void
    {
        $this->joinOn = self::defaultDay($this->yearOf($this->toYear));
    }

    public function next(): void
    {
        $this->requirePermission('people.enrolment.promote');

        $passed = $this->attempt(function (): void {
            if ($this->step === self::stepOf('years')) {
                [$from, $to, $on] = $this->years();
                PromoteYear::checkYears($from, $to);
                PromoteYear::checkJoinDay($to, $on);
            } elseif ($this->step >= self::stepOf('map')) {
                $this->preview($this->step >= self::stepOf('exceptions'));
            }
        }, fields: self::FIELDS);

        if (! $passed || $this->step >= self::stepOf('confirm')) {
            return;
        }

        // Leaving the map: only students still to be promoted can be kept back (a changed map drops the others).
        if ($this->step === self::stepOf('map')) {
            $this->except = array_values(array_intersect($this->except, array_keys($this->preview(false)->promoted)));
        }

        $this->step++;

        if ($this->step === self::stepOf('map') && $this->mappedFor !== $this->fromYear.'|'.$this->toYear) {
            $this->map = $this->suggestedMap();
            $this->except = [];
            $this->mappedFor = $this->fromYear.'|'.$this->toYear;
        }
    }

    public function back(): void
    {
        if ($this->step > self::stepOf('years') && $this->step < self::stepOf('done')) {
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

        if ($this->step !== self::stepOf('confirm')) {
            return;
        }

        $result = $this->handleFieldErrors(function (): PromotionResult {
            [$from, $to, $on] = $this->years();

            return app(PromoteYear::class)->handle($from, $to, $this->chosenMap(), $this->except, $on);
        }, fields: self::FIELDS);

        if ($result === null) {
            // Back to the step that owns the refused field; a refusal of the run itself (something changed
            // meanwhile, on the form) stays here, to confirm again.
            $this->step = self::stepOf(match ($this->refusedField) {
                'map' => 'map',
                'formError' => 'confirm',
                default => 'years',
            });

            return;
        }

        $this->outcome = $this->summarise($result, enrolLinks: true);
        $this->step = self::stepOf('done');
    }

    public function render(): View
    {
        $key = self::STEPS[$this->step];
        $data = [
            'steps' => self::STEPS,
            'current' => $key,
            'stepLabels' => array_map(fn (array $keys): string => (string) __($keys[0]), self::STEP_LABELS),
            'stepIntro' => (string) __(self::STEP_LABELS[$key][1]),
        ];

        // Only the open step's data.
        $data += match ($key) {
            'years' => [
                'fromYears' => AcademicYear::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
                'toYears' => AcademicYear::query()->open()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            ],
            'sections', 'map' => ['fromSections' => $this->sectionLabels($this->fromYear), 'toSections' => $this->sectionLabels($this->toYear)],
            'exceptions' => ['candidates' => $this->candidates()],
            'confirm' => ['preview' => ($preview = $this->previewOrNull(true)) === null ? null : $this->summarise($preview)],
            // After the run: where the school charges fees, plans and extra fees are chosen again each year (the
            // accountant, 2026-12-21), so the outcome says each promoted student starts on the default plan.
            'done' => ['feesNote' => ($this->outcome['count'] ?? 0) > 0 && app(SchoolModules::class)->isOn('fees')],
        };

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
        $on = FieldInput::requiredDate($this->joinOn, new FieldError('on', 'people.promotion.date_invalid'));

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

    /** The year being closed, the next year after it, and the day the students join that year. */
    private function pickDefaults(?AcademicYear $from): void
    {
        $to = $from === null ? null : self::yearAfter($from);
        $this->fromYear = $from->id ?? '';
        $this->toYear = $to->id ?? '';
        $this->joinOn = self::defaultDay($to);
    }

    /** Today when it falls in the next year, else that year's first day (owner ruling: an explicit date, today by default). */
    private static function defaultDay(?AcademicYear $to): string
    {
        if ($to === null) {
            return '';
        }

        $today = app(SchoolClock::class)->today()->toDateString();

        // Not clamp(): a day past the year's end falls back to its first day too.
        return $to->contains($today) ? $today : $to->starts_on->toDateString();
    }

    /** The index of a step in STEPS. */
    private static function stepOf(string $step): int
    {
        return (int) array_search($step, self::STEPS, true);
    }

    /** @return array<string, mixed> the map's chosen pairs (the sections left out are not promoted) */
    private function chosenMap(): array
    {
        return array_filter($this->map, fn (mixed $to): bool => $to !== '' && $to !== null);
    }

    /** PromoteYear's preview, once per request for each of with and without the exceptions. */
    private function preview(bool $withExceptions): PromotionResult
    {
        if (! isset($this->previewed[(int) $withExceptions])) {
            [$from, $to, $on] = $this->years();
            $this->previewed[(int) $withExceptions] = app(PromoteYear::class)->preview($from, $to, $this->chosenMap(), $withExceptions ? $this->except : [], $on);
        }

        return $this->previewed[(int) $withExceptions];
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
        $classes = SchoolClass::query()->active()->inOrder()->get()->values();
        $nextClass = [];
        foreach ($classes as $index => $class) {
            $nextClass[$class->id] = $classes->get($index + 1)?->id;
        }

        $targets = [];
        foreach ($this->sections($this->toYear) as $section) {
            $targets[$section->class_id."\0".$section->name] = $section->id;
        }

        $map = [];
        foreach ($this->sections($this->fromYear) as $section) {
            $next = $nextClass[$section->class_id] ?? null;
            $map[$section->id] = $next === null ? '' : ($targets[$next."\0".$section->name] ?? '');
        }

        return $map;
    }

    /** @return Collection<int, Section> a year's active sections, in the classes' order, then by name (read once per request) */
    private function sections(string $yearId): Collection
    {
        if (! Str::isUuid($yearId)) {
            return new Collection;
        }

        return $this->sectionsOf[$yearId] ??= Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)->with('schoolClass')->inClassOrder()->get();
    }

    /** @return array<string, string> a year's active sections, id => "V · A" */
    private function sectionLabels(string $yearId): array
    {
        return $this->sections($yearId)->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])->all();
    }

    /** @return array<string, string> the students who would be promoted, id => "Name (no) → VI · A" */
    private function candidates(): array
    {
        $preview = $this->previewOrNull(false);
        if ($preview === null) {
            return [];
        }

        $targets = $this->sectionLabels($this->toYear);
        $names = $this->namesOf(array_keys($preview->promoted));
        $options = [];
        foreach ($preview->promoted as $studentId => $sectionId) {
            $options[$studentId] = __('people.promotion.candidate', ['name' => $names[$studentId] ?? '', 'section' => $targets[$sectionId] ?? '']);
        }

        return $options;
    }

    /**
     * A promotion (or its preview) to show: how many, who is skipped and why, and who is kept back (by name). With
     * $enrolLinks (the run's outcome, for a viewer who may manage students), each student left without a place in
     * the next year (kept back, or not promoted for want of a section: not one who has left, nor one enrolled there
     * already) links to their record's "Enrol in a year" for that year, so the year end is finished from the screens.
     *
     * @return array{count: int, skipped: list<array{name: string, reason: string, enrolUrl: string|null}>, kept: list<array{name: string, enrolUrl: string|null}>}
     */
    private function summarise(PromotionResult $result, bool $enrolLinks = false): array
    {
        $names = $this->namesOf([...array_keys($result->skipped), ...$this->except]);
        $enrolUrl = fn (string $studentId): ?string => $enrolLinks
            ? $this->addUrlFor('people.student.manage', 'people.students.enrol', ['student' => $studentId, 'year' => $this->toYear])
            : null;

        $skipped = [];
        foreach ($result->skipped as $studentId => $reason) {
            $unplaced = in_array($reason, [PromotionSkip::Unmapped, PromotionSkip::NotPlaced], true);
            $skipped[] = ['name' => $names[$studentId] ?? '', 'reason' => $reason->label(), 'enrolUrl' => $unplaced ? $enrolUrl($studentId) : null];
        }

        $except = array_flip(array_filter($this->except, is_string(...)));
        $kept = [];
        foreach ($names as $studentId => $name) {
            if (isset($except[$studentId])) {
                $kept[] = ['name' => $name, 'enrolUrl' => $enrolUrl($studentId)];
            }
        }

        return ['count' => $result->count(), 'skipped' => $skipped, 'kept' => $kept];
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<string, string> student id => "First Last (admission no)", by name
     */
    private function namesOf(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));

        return Student::query()->whereIn('id', $ids)->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'admission_no'])
            ->mapWithKeys(fn (Student $student): array => [$student->id => trim($student->fullName()).($student->admission_no === '' ? '' : ' ('.$student->admission_no.')')])
            ->all();
    }
}
