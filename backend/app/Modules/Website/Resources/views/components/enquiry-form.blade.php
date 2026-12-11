{{--
    The Admissions page's enquiry form (website plan W11), in the demo's markup inside `section#inquiry`: parent or
    guardian name and email or phone, child's name and grade (two rows of two), message. A plain post to $action
    (forms.enquiry) that works with JavaScript off: CSRF, the honeypot, each refused field under itself with what was
    typed, and the demo's thank-you line once sent (its em dash replaced). `data-site-form` lets main.js mark empty
    fields before it posts.
--}}
@props(['action'])
<form class="form" id="enquiry" method="post" action="{{ $action }}" data-site-form novalidate>
  @csrf
  <div class="field-row">
    <x-site::form-field form="enquiry" name="name" :label="__('website.public.enquiry.name')" :placeholder="__('website.public.enquiry.name_placeholder')" maxlength="120" />
    <x-site::form-field form="enquiry" name="reach" :label="__('website.public.enquiry.reach')" :placeholder="__('website.public.enquiry.reach_placeholder')" maxlength="254" />
  </div>
  <div class="field-row">
    <x-site::form-field form="enquiry" name="child_name" :label="__('website.public.enquiry.child')" :placeholder="__('website.public.enquiry.child_placeholder')" maxlength="120" />
    <x-site::form-field form="enquiry" name="grade" :label="__('website.public.enquiry.grade')" :placeholder="__('website.public.enquiry.grade_placeholder')" maxlength="40" />
  </div>
  <x-site::form-field form="enquiry" name="message" :label="__('website.public.enquiry.message')" :placeholder="__('website.public.enquiry.message_placeholder')" maxlength="2000" rows="4" />
  <x-site::honeypot />
  <button class="btn btn--solid" type="submit">{{ __('website.public.enquiry.send') }}</button>
  @if (session('website.form.sent') === 'enquiry')
  <p class="form-success" role="status">{{ __('website.public.form.sent_enquiry') }}</p>
  @endif
</form>
