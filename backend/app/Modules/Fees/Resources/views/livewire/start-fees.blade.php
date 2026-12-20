{{--
    The fees start page. Before Books setup ($booksReady false): a note, and the link to Books setup for whoever may
    run it. Then the start month form; once started ($started), what was set, the correction while no charge exists
    (not $frozen), and the setup lists while fees are on.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.setup.eyebrow')" :title="__('fees.start.title')" :subtitle="__('fees.start.subtitle')" />
    <x-fees::setup.tabs current="start" :fees-on="$feesOn" />

    <x-ui::flash />

    @if (! $booksReady)
        <section class="ui-panel flex flex-col gap-3">
            <p class="ui-note ui-note-warn m-0">{{ __('fees.start.books_first') }}</p>
            @if ($booksUrl !== null)
                <div><a href="{{ $booksUrl }}" class="ui-btn ui-btn-primary">{{ __('fees.start.open_books') }}</a></div>
            @endif
            @error('formError')
                <p class="ui-note ui-note-warn m-0" role="alert">{{ $message }}</p>
            @enderror
        </section>
    @else
        @if ($started !== null)
            <section class="ui-panel flex flex-col gap-3" aria-labelledby="fees-started">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 id="fees-started" class="m-0 text-[18px]">{{ __('fees.start.started_title') }}</h2>
                    <span @class(['ui-pill', $feesOn ? 'ui-pill-good' : 'ui-pill-mute'])>{{ __($feesOn ? 'fees.start.fees_on' : 'fees.start.fees_off') }}</span>
                </div>
                @if (! $feesOn)
                    <p class="ui-note ui-note-warn m-0">{{ __($ledgerOn ? 'fees.start.fees_off_hint' : 'fees.start.ledger_off_hint') }}</p>
                @endif
                <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                    <dt class="text-muted">{{ __('fees.start.switch_over') }}</dt>
                    <dd class="m-0">{{ $switchOver }}</dd>
                    <dt class="text-muted">{{ __('fees.start.start_month') }}</dt>
                    <dd class="m-0">{{ $started }}</dd>
                </dl>
            </section>

            {{-- What is still to do before a student can be charged (full test walk 2, Major 7). --}}
            @if ($todo !== null && $todo !== [])
                <section class="ui-panel flex flex-col gap-2" aria-labelledby="fees-todo">
                    <h2 id="fees-todo" class="m-0 text-[18px]">{{ __('fees.start.todo_title') }}</h2>
                    <ol class="m-0 flex list-decimal flex-col gap-1.5 pl-5">
                        @foreach ($todo as $step)
                            <li>
                                {{ $step['text'] }}
                                @if ($step['url'] !== null)
                                    <a href="{{ $step['url'] }}" class="underline">{{ __('fees.start.todo.open') }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </section>
            @elseif ($todo !== null)
                <p class="ui-note ui-note-good m-0" role="status">{{ __('fees.start.todo_done') }}</p>
            @endif

            {{-- The plan a student is billed on until one is set for them (pilot browser test, minor 21). --}}
            <div class="ui-panel">
                <h2 class="mt-0 mb-1 text-[18px]">{{ __('fees.start.default_plan') }}</h2>
                <p class="mt-0 mb-4 text-muted">{{ __('fees.start.default_plan_intro') }}</p>
                <x-ui::form submit="saveDefaultPlan" :submit-label="__('ui.form.save')">
                    <x-ui::field.select name="defaultPlan" :label="__('fees.start.default_plan')" :options="$plans" :placeholder="false" required />
                </x-ui::form>
            </div>
        @endif

        @if (! $frozen)
            <div class="ui-panel">
                <h2 class="mt-0 mb-1 text-[18px]">{{ __($started === null ? 'fees.start.form_title' : 'fees.start.change_title') }}</h2>
                <p class="mt-0 mb-4 text-muted">{{ __($started === null ? 'fees.start.form_intro' : 'fees.start.change_intro', ['date' => $switchOver]) }}</p>
                <x-ui::form submit="save" :submit-label="$started === null ? __('fees.start.save') : __('ui.form.save')">
                    <x-ui::field.select name="startMonth" :label="__('fees.start.start_month')" :hint="__('fees.start.start_month_hint')" :options="$months" :placeholder="false" required />
                    <x-ui::field.toggle name="remindOpeningArrears" :label="__('fees.start.remind_opening_arrears')" :hint="__('fees.start.remind_opening_arrears_hint')" />
                </x-ui::form>
            </div>
        @endif
    @endif
</div>
