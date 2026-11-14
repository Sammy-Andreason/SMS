{{--
    Full-page layout for the owner area (Livewire #[Layout('owner::layouts.owner')]): the platform's own frame, with
    no school in it. The owner reaches a school only through "Open school" under a support grant.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('ui::layouts.head')
</head>
<body class="min-h-screen">
    <div class="grid min-h-screen md:grid-cols-[248px_minmax(0,1fr)]">
        <aside class="border-b border-line border-t-4 border-t-brand bg-surface px-3.5 pt-5 pb-6 md:sticky md:top-0 md:h-screen md:overflow-y-auto md:border-r md:border-b-0 md:pb-8">
            <div class="flex items-center gap-2.5 px-2 pb-4">
                <span class="grid size-11 flex-none place-items-center rounded-full bg-accent font-display text-[15px] font-bold text-accent-ink" aria-hidden="true">{{ __('owner.initials') }}</span>
                <b class="block font-display text-[15px] leading-tight font-bold">{{ __('owner.title') }}</b>
            </div>
            <nav aria-label="{{ __('ui.shell.nav_label') }}" class="flex flex-col gap-0.5">
                <a href="{{ route('owner.schools') }}" class="ui-nav-link" @if (request()->routeIs('owner.schools')) aria-current="page" @endif>
                    <span class="size-1.5 flex-none rounded-full bg-current opacity-60" aria-hidden="true"></span>
                    {{ __('owner.nav.schools') }}
                </a>
                <a href="{{ route('owner.schools.create') }}" class="ui-nav-link" @if (request()->routeIs('owner.schools.create')) aria-current="page" @endif>
                    <span class="size-1.5 flex-none rounded-full bg-current opacity-60" aria-hidden="true"></span>
                    {{ __('owner.nav.add_school') }}
                </a>
            </nav>
        </aside>

        <div class="flex min-w-0 flex-col">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-surface px-4 py-3.5 md:px-7">
                <div class="flex flex-wrap items-center gap-2 text-muted">
                    <b class="text-ink">{{ __('owner.title') }}</b>
                </div>
                <div class="flex flex-wrap items-center gap-2.5 text-[13px]">
                    <span>{{ __('owner.signed_in') }}</span>
                    <x-ui::logout-button />
                </div>
            </header>
            <main class="flex w-full max-w-[1240px] flex-col gap-5 px-4 pt-6 pb-16 md:px-7">
                {{ $slot }}
            </main>
        </div>
    </div>
</body>
</html>
