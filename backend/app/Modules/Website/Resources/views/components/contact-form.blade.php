{{--
    The Contact page's quick message form (website plan W9, W11), in the demo's markup: name, email or phone, message.
    A plain post to $action (forms.contact) that works with JavaScript off: CSRF, the honeypot, each refused field
    under itself with what was typed, and the demo's thank-you line once sent (its em dash replaced). `data-site-form`
    lets main.js mark empty fields before it posts. $heading the line above it (left out when blank).
--}}
@props(['heading' => '', 'action'])
@if (filled($heading))
<h3>{{ $heading }}</h3>
@endif
<form class="form" id="message" method="post" action="{{ $action }}" data-site-form novalidate>
  @csrf
  <x-site::form-field form="message" name="name" :label="__('website.public.contact.name')" :placeholder="__('website.public.contact.name_placeholder')" maxlength="120" />
  <x-site::form-field form="message" name="reach" :label="__('website.public.contact.reach')" :placeholder="__('website.public.contact.reach_placeholder')" maxlength="254" />
  <x-site::form-field form="message" name="message" :label="__('website.public.contact.message')" :placeholder="__('website.public.contact.message_placeholder')" maxlength="2000" rows="3" />
  <x-site::honeypot />
  <button class="btn btn--solid" type="submit">{{ __('website.public.contact.send') }}</button>
  @if (session('website.form.sent') === 'contact')
  <p class="form-success" role="status">{{ __('website.public.form.sent_contact') }}</p>
  @endif
</form>
