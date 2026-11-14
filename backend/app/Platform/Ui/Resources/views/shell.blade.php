@props(['shell'])
{{--
    The school web's frame, after the prototype: a left rail with the school's logo and the navigation the user
    may see, a top bar with the school name, "Owner area" (for the platform owner here as support), "Switch school" (only for
    staff of more than one school), the
    signed-in person's name as the school has it on their staff record, and Sign out. $shell is a ShellView.
--}}
@php /** @var \App\Platform\Ui\ShellView $shell */ @endphp
<div class="grid min-h-screen md:grid-cols-[248px_minmax(0,1fr)]">
    <aside class="border-b border-line border-t-4 border-t-brand bg-surface px-3.5 pt-5 pb-6 md:sticky md:top-0 md:h-screen md:overflow-y-auto md:border-r md:border-b-0 md:pb-8">
        <div class="flex items-center gap-2.5 px-2 pb-4">
            @if ($shell->logoUrl !== null)
                <img src="{{ $shell->logoUrl }}" alt="{{ __('ui.shell.logo_alt', ['school' => $shell->school->name]) }}" class="size-11 flex-none rounded-full bg-white object-contain">
            @else
                <span class="grid size-11 flex-none place-items-center rounded-full bg-accent font-display text-[15px] font-bold text-accent-ink" aria-hidden="true">{{ $shell->schoolInitials }}</span>
            @endif
            <b class="block font-display text-[15px] leading-tight font-bold">{{ $shell->school->name }}</b>
        </div>
        <nav aria-label="{{ __('ui.shell.nav_label') }}" class="flex flex-col gap-0.5">
            @foreach ($shell->items as $item)
                <a href="{{ $item['url'] }}" class="ui-nav-link" data-icon="{{ $item['icon'] }}" @if ($item['active']) aria-current="page" @endif>
                    <span class="size-1.5 flex-none rounded-full bg-current opacity-60" aria-hidden="true"></span>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
    </aside>

    <div class="flex min-w-0 flex-col">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-surface px-4 py-3.5 md:px-7">
            <div class="flex flex-wrap items-center gap-2 text-muted">
                <b class="text-ink">{{ $shell->school->name }}</b>
            </div>
            <div class="flex flex-wrap items-center gap-2.5 text-[13px]">
                @if ($shell->ownerAreaUrl !== null)
                    <a href="{{ $shell->ownerAreaUrl }}" class="ui-btn ui-btn-ghost ui-btn-sm">{{ __('ui.shell.owner_area') }}</a>
                @endif
                @if ($shell->canSwitchSchool)
                    <a href="{{ url('/schools') }}" class="ui-btn ui-btn-ghost ui-btn-sm">{{ __('ui.shell.switch_school') }}</a>
                @endif
                <span class="grid size-[30px] place-items-center rounded-full bg-accent-soft text-xs font-bold text-accent" aria-hidden="true">{{ $shell->personInitials }}</span>
                <span>{{ $shell->personName }}</span>
                <x-ui::logout-button />
            </div>
        </header>
        <main class="flex w-full max-w-[1240px] flex-col gap-5 px-4 pt-6 pb-16 md:px-7">
            {{ $slot }}
        </main>
    </div>
</div>
