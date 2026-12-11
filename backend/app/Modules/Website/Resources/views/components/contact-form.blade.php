{{--
    The Contact page's quick message form (website plan W9, Demo to views), in the demo's markup: name, email or phone,
    message. Markup only: W11 makes it post (its route, the honeypot, the thank-you line and the errors). $heading the
    line above it (left out when blank), $action the Contact page's address.
--}}
@props(['heading' => '', 'action'])
@if (filled($heading))
<h3>{{ $heading }}</h3>
@endif
<form class="form" method="post" action="{{ $action }}">
  @csrf
  <label class="field">{{ __('website.public.contact.name') }}
    <input type="text" name="name" required maxlength="120" placeholder="{{ __('website.public.contact.name_placeholder') }}">
  </label>
  <label class="field">{{ __('website.public.contact.reach') }}
    <input type="text" name="contact" required maxlength="254" placeholder="{{ __('website.public.contact.reach_placeholder') }}">
  </label>
  <label class="field">{{ __('website.public.contact.message') }}
    <textarea name="message" rows="3" required maxlength="2000" placeholder="{{ __('website.public.contact.message_placeholder') }}"></textarea>
  </label>
  <button class="btn btn--solid" type="submit">{{ __('website.public.contact.send') }}</button>
</form>
