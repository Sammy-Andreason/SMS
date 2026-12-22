<?php

declare(strict_types=1);

namespace App\Modules\Fees;

use App\Modules\Fees\Console\PostingExamples;
use App\Modules\Fees\Contracts\ChargeCreator;
use App\Modules\Fees\Ledger\FeesAccountUsage;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Ledger\FeesSourceReferences;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\People\FeesEnrolmentChangeGate;
use App\Modules\Fees\Support\FeesChargeCreator;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class FeesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A fee head's income and concession accounts are in use: the ledger never archives them (ArchiveAccount).
        $this->app->tag([FeesAccountUsage::class], ChartAccounts::USAGE_TAG);
        // Receivable per student ties to the outstanding charges and advance to the unallocated payment money
        // (ledger:verify), and a month with charges still to generate is not closed.
        $this->app->tag([FeesSubledgerChecks::class], SubledgerChecks::TAG);
        $this->app->tag([FeesCloseChecks::class], CloseChecks::TAG);
        // A payment's or refund's bank reference, for Banking's matcher (F3a).
        $this->app->tag([FeesSourceReferences::class], SourceReferences::TAG);
        // Another module's charges (design 4.2; Stage 5 calls it).
        $this->app->bind(ChargeCreator::class, FeesChargeCreator::class);
        // An enrolment with money on it is not voided (design 4.3). People binds its default only when none is bound.
        $this->app->bind(EnrolmentChangeGate::class, FeesEnrolmentChangeGate::class);
    }

    public function boot(): void
    {
        // The fees screens' views (`fees::livewire.*`) and components (`<x-fees::setup.tabs>`), and Livewire's name
        // for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'fees');
        Livewire::addNamespace('fees', classNamespace: 'App\\Modules\\Fees\\Livewire');
        Blade::anonymousComponentPath(__DIR__.'/Resources/views/components', 'fees');
        // The accountant's sign-off copy of the posting recipes' worked examples (design 10.5).
        $this->commands([PostingExamples::class]);

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'fees.head' => FeeHead::class,
            'fees.concession_type' => FeeConcessionType::class,
            'fees.schedule' => FeeScheduleVersion::class,
            'fees.schedule_line' => FeeScheduleLine::class,
            'fees.schedule_plan_term' => FeeSchedulePlanTerm::class,
            'fees.instalment' => FeePlanInstalment::class,
            'fees.enrolment' => FeeEnrolment::class,
            'fees.enrolment_plan' => FeeEnrolmentPlan::class,
            'fees.enrolment_head' => FeeEnrolmentHead::class,
            'fees.concession' => FeeConcession::class,
            'fees.payment' => FeePayment::class,
            'fees.charge' => FeeCharge::class,
            'fees.allocation' => FeeAllocation::class,
            'fees.adjustment_request' => FeeAdjustmentRequest::class,
            'fees.refund' => FeeRefund::class,
            'fees.class_acceptance' => FeeClassAcceptance::class,
            'fees.deposit' => FeeDeposit::class,
            'fees.deposit_release' => FeeDepositRelease::class,
            FeePaymentClaim::TARGET_KIND => FeePaymentClaim::class,
        ]);
    }
}
