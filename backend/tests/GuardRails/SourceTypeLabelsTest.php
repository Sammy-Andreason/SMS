<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Lang;
use Symfony\Component\Finder\Finder;

/*
 * Every source type a module posts journals under has plain words on the ledger's screens (live test M1): the journals
 * list's Source column and filter and a journal's own page show `ledger.source_type.<type>`, and without it the raw
 * key. A module names its source types in `SOURCE_TYPE` constants, which every PostingRequest is built from (a
 * reversal reuses its original's), so walking them finds a new one the day it is added.
 */

it('finds every source type in a SOURCE_TYPE constant, and gives each one words', function (): void {
    $types = [];
    foreach (Finder::create()->files()->in(app_path('Modules'))->name('*.php')->contains('const string SOURCE_TYPE') as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getRealPath(), strlen(app_path()) + 1));
        $type = constant("{$class}::SOURCE_TYPE");
        $types[] = is_string($type) ? $type : throw new LogicException("{$class}::SOURCE_TYPE is not a string.");
    }
    $types = array_values(array_unique($types));

    // The ones the live test found as raw keys are among them, so the walk is not looking in the wrong place.
    expect($types)->toContain('banking.adjustment', 'banking.transfer', 'payables.bill', 'payables.bill_payment', 'payables.petty_cash_voucher');
    foreach ($types as $type) {
        expect(Lang::has("ledger.source_type.{$type}"))->toBeTrue("No words for the source type [{$type}].");
    }

    // Every PostingRequest names its source type through such a constant, or reuses its original's (a reversal).
    foreach (Finder::create()->files()->in(app_path())->name('*.php')->contains('new PostingRequest(') as $file) {
        foreach (array_slice(explode('new PostingRequest(', $file->getContents()), 1) as $call) {
            expect(preg_match('/SOURCE_TYPE|\$original->source_type/', substr($call, 0, 300)))->toBe(1, "{$file->getFilename()} builds a PostingRequest whose source type is not a SOURCE_TYPE constant.");
        }
    }
});
