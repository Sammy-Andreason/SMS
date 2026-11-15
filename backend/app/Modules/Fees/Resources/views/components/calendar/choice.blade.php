@props(['choices', 'hasAfter', 'endsOn'])
{{--
    The calendar screen's choice for the fee months after the academic year ends (D3, `fees.calendar.last_issue_month`):
    each in its own month (the default) or with an earlier month's instalment. Only when some month falls after it.
--}}
@if ($hasAfter)
    <div class="max-w-[420px]">
        <x-ui::field.select name="lastIssueMonth" :label="__('fees.calendar.choice', ['date' => $endsOn])" :hint="__('fees.calendar.choice_hint')"
            :options="$choices" :placeholder="false" live />
    </div>
@endif
