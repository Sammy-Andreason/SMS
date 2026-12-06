{{--
    The statements imported (Statements\Index): $waiting (the user's background imports still waiting or refused, with
    why; the page polls while one waits), then the statements in the kit's report table ($columns, $rows, $links to each
    statement's page) and the pages ($more).
--}}
<div class="flex flex-col gap-5" @if ($polling) wire:poll.5s @endif>
    <x-ui::page-header :eyebrow="__('banking.eyebrow')" :title="__('banking.statements.title')" :subtitle="__('banking.statements.intro')">
        <x-slot:actions>
            <a href="{{ $importUrl }}" class="ui-btn ui-btn-primary">{{ __('banking.statement.import_title') }}</a>
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @foreach ($waiting as $import)
        @if ($import['queued'])
            <p class="ui-note m-0" role="status">{{ __('banking.statements.waiting', ['bank' => $import['bank'], 'date' => $import['at']]) }}</p>
        @else
            <div class="ui-note ui-note-bad m-0" role="alert">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="m-0">{{ __('banking.statements.refused', ['bank' => $import['bank'], 'date' => $import['at']]) }}</p>
                    <button type="button" class="ui-btn ui-btn-sm" wire:click="dismiss(@js($import['id']))">{{ __('banking.statements.dismiss') }}</button>
                </div>
                <ul class="m-0 mt-1 pl-5">
                    @foreach ($import['messages'] as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endforeach

    @if ($rows === [])
        <x-ui::empty-state :title="__('banking.statements.empty')" />
    @else
        <x-ui::report-table :columns="$columns" :rows="$rows" :page="$page" :links="$links" />
    @endif

    <x-ui::report-pager :page="$page" :more="$more" />
</div>
