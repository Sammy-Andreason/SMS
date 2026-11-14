<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
{{-- "Screen · School" inside a school (two tabs on two schools tell apart); the screen's own title elsewhere. --}}
@php($schoolName = app(\App\Platform\Tenancy\CurrentSchool::class)->get()?->name)
<title>{{ implode(' · ', array_filter([$title ?? null, $schoolName])) ?: __('ui.app_name') }}</title>
@vite(['resources/css/app.css', 'resources/js/app.js'])
