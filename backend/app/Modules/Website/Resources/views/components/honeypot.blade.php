{{--
    The public forms' honeypot (website plan N24): a field named SiteForms::HONEYPOT (`office_note`: no autofill
    meaning, the same for every school) that people never see or reach, kept off-screen by an inline style (never
    `hidden` or `display:none`, which some robots skip), out of the tab order and of autofill. A message that comes
    with it filled is kept as possible spam and emails nobody (ReceiveMessage).
--}}
<div style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
  <label>{{ __('website.public.form.honeypot') }}
    <input type="text" name="{{ \App\Modules\Website\Http\Public\SiteForms::HONEYPOT }}" value="" tabindex="-1" autocomplete="off">
  </label>
</div>
