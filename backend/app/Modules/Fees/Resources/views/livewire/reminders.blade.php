{{--
    Overdue reminders (Livewire\Reminders): a warning while no SMS gateway is set up ($noGateway), this month's
    SMS against the cap ($sent, $cap), the settings form with how reminders go ($channels), and today's preview ($rows,
    a page of $total, $more not shown), each with the text it would send and, by SMS, its segments. The SMS parts
    show only while the form's choice is SMS ($bySms).
    The log is its own page ($logUrl, null for one who may not open it). No phone is shown.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('fees.reminders.eyebrow')" :title="__('fees.reminders.title')" :subtitle="__('fees.reminders.intro')">
        <x-slot:actions>
            @if ($logUrl !== null)
                <a href="{{ $logUrl }}" class="ui-btn">{{ __('fees.reminders.open_log') }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @if ($noGateway)
        <p class="ui-note ui-note-warn m-0" role="status">{{ __('fees.reminders.no_gateway') }}</p>
    @endif

    @if ($bySms)
        <section class="ui-panel flex flex-col gap-2" aria-labelledby="reminders-usage">
            <h2 id="reminders-usage" class="m-0 text-[18px]">{{ __('fees.reminders.usage_title') }}</h2>
            <p class="m-0">{{ __('fees.reminders.usage', ['sent' => $sent, 'cap' => $cap]) }}</p>
            <p class="m-0 text-muted">{{ __('fees.reminders.usage_hint') }}</p>
        </section>
    @endif

    <div class="ui-panel">
        <h2 class="mt-0 mb-1 text-[18px]">{{ __('fees.reminders.form_title') }}</h2>
        <p class="mt-0 mb-4 text-muted">{{ __('fees.reminders.form_intro') }}</p>
        <x-ui::form submit="save" :submit-label="__('ui.form.save')">
            <x-ui::field.toggle name="enabled" :label="__('fees.reminders.enabled')" :hint="__('fees.reminders.enabled_hint')" />
            @if (count($channels) > 1)
                <x-ui::field.select name="channel" :label="__('fees.reminders.channel')" :hint="__('fees.reminders.channel_hint')" :options="$channels" :placeholder="false" live required />
            @endif
            <x-ui::field.text name="days" :label="__('fees.reminders.days')" :hint="__('fees.reminders.days_hint')" required />
            <x-ui::field.text name="repeatDays" :label="__('fees.reminders.repeat_days')" :hint="__('fees.reminders.repeat_days_hint')" inputmode="numeric" required />
            <x-ui::field.text name="sendAt" :label="__('fees.reminders.send_at')" :hint="__('fees.reminders.send_at_hint')" required />
            @if ($bySms)
                <x-ui::field.textarea name="template" :label="__('fees.reminders.template')" :hint="__('fees.reminders.template_hint', ['placeholders' => $placeholders])" rows="4" required />
            @endif
        </x-ui::form>
    </div>

    <section class="ui-panel flex flex-col gap-3" aria-labelledby="reminders-preview">
        <h2 id="reminders-preview" class="m-0 text-[18px]">{{ __('fees.reminders.preview_title') }}</h2>
        @if (! $on)
            <p class="ui-note ui-note-warn m-0">{{ __('fees.reminders.preview_off') }}</p>
        @elseif ($total === 0)
            <p class="m-0 text-muted">{{ __('fees.reminders.preview_none') }}</p>
        @else
            <p class="m-0 text-muted">{{ __('fees.reminders.preview_count', ['count' => $total]) }}</p>
            <div class="overflow-x-auto">
                <table class="ui-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('fees.reminders.student') }}</th>
                            <th scope="col">{{ __('fees.reminders.guardian') }}</th>
                            <th scope="col">{{ __('fees.reminders.step') }}</th>
                            <th scope="col">{{ __('fees.reminders.overdue') }}</th>
                            <th scope="col">{{ __('fees.reminders.since') }}</th>
                            <th scope="col">{{ __('fees.reminders.text') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="preview-{{ $loop->index }}">
                                <td><a href="{{ $row['url'] }}">{{ $row['student'] }}</a></td>
                                <td>{{ $row['guardian'] ?? __($bySms ? 'fees.reminders.no_phone' : 'fees.reminders.no_parent') }}</td>
                                <td>{{ $row['step'] }}</td>
                                <td>{{ $row['amount'] }}</td>
                                <td>{{ $row['since'] }}</td>
                                <td>
                                    <span class="block">{{ $row['text'] }}</span>
                                    @if ($row['segments'] !== null)
                                        <span @class(['ui-pill', $row['segments'] === 1 ? 'ui-pill-good' : 'ui-pill-mute'])>{{ trans_choice('fees.reminders.segments', $row['segments'], ['count' => $row['segments']]) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($more > 0)
                <p class="m-0 text-muted">{{ __('fees.reminders.preview_more', ['count' => $more]) }}</p>
            @endif
        @endif
    </section>
</div>
