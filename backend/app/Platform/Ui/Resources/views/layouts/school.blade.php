{{-- Full-page layout for the school web's screens (Livewire #[Layout('ui::layouts.school')]). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('ui::layouts.head')
</head>
<body class="min-h-screen">
    <x-ui::shell :shell="app(\App\Platform\Ui\Shell::class)->current()">
        {{ $slot }}
    </x-ui::shell>
</body>
</html>
