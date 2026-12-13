{{-- The attendance settings (Settings): period attendance on or off, the review window and the alert window. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('attendance.eyebrow')" :title="__('attendance.settings.title')" :subtitle="__('attendance.settings.subtitle')" />
    <x-ui::flash />

    <div class="ui-panel">
        <x-ui::form submit="save" :submit-label="__('attendance.settings.save')">
            <x-ui::field.toggle name="periodAttendance" :label="__('settings.attendance.label.attendance.period_attendance')" full />
            <x-ui::field.text name="reviewWindow" :label="__('settings.attendance.label.attendance.review_window_school_days')"
                :hint="__('attendance.settings.review_window_hint')" inputmode="numeric" required />
            <x-ui::field.text name="alertHours" :label="__('settings.attendance.label.attendance.alert_within_hours')"
                :hint="__('attendance.settings.alert_hours_hint')" inputmode="numeric" required />
        </x-ui::form>
    </div>
</div>
