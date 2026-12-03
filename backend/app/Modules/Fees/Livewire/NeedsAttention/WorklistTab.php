<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

/**
 * What the Needs attention tabs share (design 7.1; simplify C11 #9, the shell of Refunds\Index and WriteOffs): the tab
 * bar with each kind's count, read once a render from Queries\NeedsAttention (the lists, forgotten after an action:
 * done()), the student column, and the flash of what an action did. Each tab is its own kit table on its own route,
 * the accountant's (fees.charge.adjust: the route holds it, as the setup lists do, and every row action checks it).
 */
trait WorklistTab
{
    /** Each tab: its route, its label (with its count) and what it lists. */
    private const array TABS = [
        'leavers' => ['fees.attention', 'fees.attention.tabs.leavers', 'fees.attention.about.leavers'],
        'readmitted' => ['fees.attention.readmitted', 'fees.attention.tabs.readmitted', 'fees.attention.about.readmitted'],
        'class' => ['fees.attention.class', 'fees.attention.tabs.class', 'fees.attention.about.class'],
        'plan' => ['fees.attention.plan', 'fees.attention.tabs.plan', 'fees.attention.about.plan'],
        'advance' => ['fees.attention.advance', 'fees.attention.tabs.advance', 'fees.attention.about.advance'],
    ];

    /** @var array{leavers?: list<string>, readmitted?: array<string, array{back: CarbonImmutable, away: CarbonImmutable|null}>, advance?: array<string, Money>} this request's lists */
    private array $lists = [];

    /** @return list<string> */
    protected function leavers(): array
    {
        return $this->lists['leavers'] ??= Worklist::leavers();
    }

    /** @return array<string, array{back: CarbonImmutable, away: CarbonImmutable|null}> */
    protected function readmitted(): array
    {
        return $this->lists['readmitted'] ??= Worklist::readmitted();
    }

    /** @return array<string, Money> */
    protected function toApply(): array
    {
        return $this->lists['advance'] ??= Worklist::advance();
    }

    /**
     * After an action: the lists read again on the next render, and what it did in the flash.
     *
     * @param  array<string, string|int>  $replace
     */
    protected function done(string $key, array $replace): void
    {
        $this->lists = [];
        session()->flash('status', __($key, $replace));
    }

    /** The column of the student's name, $name of each row, linked to their fees page ($id). */
    protected static function studentColumn(Closure $name, Closure $id): Column
    {
        $school = app(CurrentSchool::class)->require();

        return Column::make('student', 'fees.attention.student')->format($name)
            ->link(fn (Model $row): string => route('fees.students.show', ['school' => $school, 'student' => $id($row)]));
    }

    /** The page: the tab bar, what $tab lists, and its table. */
    protected function worklist(string $tab): View
    {
        $school = app(CurrentSchool::class)->require();
        $counts = [
            'leavers' => count($this->leavers()),
            'readmitted' => count($this->readmitted()),
            'class' => Worklist::classCorrections()->count(),
            'plan' => Worklist::defaultPlans()->count(),
            'advance' => count($this->toApply()),
        ];
        $labels = [];
        $urls = [];
        foreach (self::TABS as $kind => [$route, $label]) {
            $labels[$kind] = (string) __($label, ['count' => $counts[$kind]]);
            $urls[$kind] = route($route, ['school' => $school]);
        }

        return view('fees::livewire.needs-attention', [
            'tab' => $tab,
            'kinds' => array_keys(self::TABS),
            'labels' => $labels,
            'urls' => $urls,
            'about' => (string) __(self::TABS[$tab][2]),
            'applyAll' => $tab === 'advance' && $counts['advance'] > 0,
            'table' => $this->table(),
        ])->title(__('fees.attention.title'));
    }
}
