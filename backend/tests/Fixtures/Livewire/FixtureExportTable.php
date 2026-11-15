<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Ui\Table\WithExport;
use Illuminate\Contracts\View\View;
use Tests\Fixtures\Reports\FixtureReport;

/**
 * The fixture kit table with an Export button over FixtureReport: `count` rows, and heavy (queued) above 50.
 */
class FixtureExportTable extends FixtureTable
{
    use WithExport;

    public int $count = 3;

    protected function report(): Report
    {
        return app(ReportRegistry::class)->get(FixtureReport::KEY);
    }

    /** @return array<string, int> */
    protected function reportParams(): array
    {
        return ['count' => $this->count];
    }

    /** @param  array<string, mixed>  $params */
    protected function exportIsHeavy(ReportFormat $format, array $params): bool
    {
        return $this->count > 50;
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', ['title' => 'fixture.things.title', 'table' => $this->table(), 'export' => $this->exportState()]);
    }
}
