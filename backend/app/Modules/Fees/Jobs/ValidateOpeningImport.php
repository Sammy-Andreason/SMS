<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Import\OpeningRowValidator;
use App\Modules\Fees\Import\OpeningSheetReader;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Platform\Money\Money;
use Illuminate\Support\Facades\Storage;

/**
 * Reads and checks an uploaded opening balances import (C15), in the school it was uploaded in, and saves only the
 * import: validated with its rows (encrypted) and a summary when every row passed, else failed with its errors by row
 * and no rows. Refused on the header row while opening balances are locked (the switch-over month closed, or no
 * Books setup). The upload is deleted once read, whatever happens.
 */
final class ValidateOpeningImport extends OpeningImportJob
{
    public function handle(OpeningSheetReader $reader, OpeningBalancesLock $lock): void
    {
        $disk = Storage::disk(FeeOpeningImport::UPLOAD_DISK);
        $path = FeeOpeningImport::uploadPathFor($this->schoolId, $this->importId);

        try {
            $import = FeeOpeningImport::query()->find($this->importId);
            if ($import === null || $import->status !== OpeningImportStatus::Validating) {
                return;
            }
            $read = $disk->exists($path) ? $reader->read($disk->path($path)) : ['errors' => [(string) __('fees.opening.import.error.unreadable')], 'rows' => []];
        } finally {
            FeeOpeningImport::discardUpload($this->schoolId, $this->importId);
        }

        $switchOver = $lock->switchOver();
        if ($read['errors'] !== [] || $switchOver === null || $lock->isLocked($switchOver)) {
            $import->fail([1 => $read['errors'] !== [] ? $read['errors'] : [(string) __('fees.opening.locked')]]);

            return;
        }

        $checked = OpeningRowValidator::check($read['rows'], $switchOver);
        if ($checked['errors'] !== []) {
            $import->fail($checked['errors']);

            return;
        }

        $counts = ['arrears' => 0, 'credits' => 0, 'deposits' => 0];
        $totals = ['owed' => Money::zero(), 'credit' => Money::zero(), 'deposit' => Money::zero()];
        foreach ($checked['rows'] as $row) {
            if ($row->amount !== null) {
                [$count, $total] = $row->isCredit() ? ['credits', 'credit'] : ['arrears', 'owed'];
                $counts[$count]++;
                $totals[$total] = $totals[$total]->plus($row->amount);
            }
            if ($row->deposit !== null) {
                $counts['deposits']++;
                $totals['deposit'] = $totals['deposit']->plus($row->deposit);
            }
        }
        $summary = ['students' => count($checked['rows']), ...$counts, 'owed' => $totals['owed']->chhetrum, 'credit' => $totals['credit']->chhetrum, 'deposit' => $totals['deposit']->chhetrum];
        $import->fill([
            'status' => OpeningImportStatus::Validated,
            'rows' => $read['rows'],
            'errors' => [],
            'summary' => $summary,
        ])->save();
    }

    protected function workingStatus(): OpeningImportStatus
    {
        return OpeningImportStatus::Validating;
    }
}
