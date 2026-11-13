{{-- Full-page layout for the pages outside a school: sign-in, the school chooser, not linked. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('ui::layouts.head')
</head>
<body class="min-h-screen bg-surface-2">
    <main class="grid min-h-screen place-items-center px-4 py-10">
        <div class="w-full max-w-[420px] rounded-ui border border-line border-t-4 border-t-brand bg-surface p-6 shadow-sm">
            {{ $slot }}
        </div>
    </main>
</body>
</html>
