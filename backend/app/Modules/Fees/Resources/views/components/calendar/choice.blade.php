@props(['choices', 'endsOn'])
{{--
    The calendar screen's choice for the fee months after the academic year ends (D3, `fees.calendar.last_issue_month`):
    each in its own month (the default) or with the instalment of the year's last month. None ($choices empty) when no
    month falls after it.
--}}
@if ($choices !== [])
    <div class="max-w-[420px]">
        <x-ui::field.select name="lastIssueMonth" :label="__('fees.calendar.choice', ['date' => $endsOn])" :hint="__('fees.calendar.choice_hint')"
            :options="$choices" :placeholder="false" live />
    </div>
@endif
