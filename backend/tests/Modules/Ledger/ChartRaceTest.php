<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Str;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Two connections, as two requests, outside the test's wrapping transaction. The other process starts applying the
 * chart (its first account written, its transaction still open). This connection's apply sees no account yet, so
 * it gets as far as its own first insert, waits there on the unique (school_id, code) index for the other's commit,
 * and is refused as already applied: one chart, never two half-charts.
 */
it('two applies at once give one chart and refuse the second', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);

        $holder = RaceHolder::start('ledger_chart_race_holder', <<<'PHP'
            $pdo->prepare("insert into ledger_accounts (id, school_id, code, name, type, is_postable, is_control, created_at, updated_at) values (?, ?, '1000', 'Cash and bank', 'asset', false, false, now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'applied';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $refusal = refusedWith(fn () => app(ApplyChartTemplate::class)->handle());

        expect($holder->output())->toBe('applied')
            ->and($refusal)->toBe('chart|ledger.chart.already_applied')
            ->and(LedgerAccount::query()->pluck('code')->all())->toBe(['1000']);
    } finally {
        $holder?->close();
        RaceConnection::close($school, fn () => LedgerAccount::query()->get()->each(fn (LedgerAccount $account) => $account->delete()));
    }
});
