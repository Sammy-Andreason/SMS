{{-- A staff member's record to read: Details and Qualifications (P2), Position and Bank account (P3), Documents (P4);
     the CID and the account as the viewer may see them ($bankAccounts and $documents are null for anyone without
     people.staff.private). A document's Download and Void are buttons: its link is minted only when Download is
     pressed, and Void opens the kit's void dialog with a reason. --}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.staff.title')" :title="$staff->name">
        <x-slot:actions>
            <a href="{{ $backUrl }}" class="ui-btn">{{ __('people.staff.back') }}</a>
            @if ($editUrl !== null)
                <a href="{{ $editUrl }}" class="ui-btn ui-btn-primary">{{ __('people.staff.edit_button') }}</a>
            @endif
        </x-slot:actions>
    </x-ui::page-header>

    <x-ui::flash />

    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror

    @if ($staff->archived_at !== null)
        <div class="flex flex-wrap gap-2">
            <span class="ui-pill ui-pill-mute">{{ __('people.staff.archived') }}</span>
        </div>
    @endif

    <div class="ui-panel flex flex-col gap-4">
        <section>
            <h3 class="m-0 mb-2 text-[15px]">{{ __('people.staff.details') }}</h3>
            <dl class="m-0 grid gap-x-4 gap-y-1.5 sm:grid-cols-[max-content_1fr]">
                @foreach ($details as $row)
                    <dt class="text-muted">{{ $row['label'] }}</dt>
                    @if ($row['value'] === null)
                        <dd class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</dd>
                    @else
                        <dd class="m-0 break-words">{{ $row['value'] }}</dd>
                    @endif
                @endforeach
            </dl>
        </section>

        <section class="border-t border-line pt-4">
            <h3 class="m-0 mb-2 text-[15px]">{{ __('people.staff.qualifications') }}</h3>
            @if ($staff->qualifications === null)
                <p class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</p>
            @else
                <p class="m-0 break-words whitespace-pre-line">{{ $staff->qualifications }}</p>
            @endif
        </section>

        <section class="border-t border-line pt-4">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <h3 class="m-0 text-[15px]">{{ __('people.staff.position.title') }}</h3>
                @if ($positionUrl !== null)
                    <a href="{{ $positionUrl }}" class="ui-btn">{{ __('people.staff.change') }}</a>
                @endif
            </div>
            @php($current = collect($positions['rows'])->firstWhere('id', $positions['current']))
            @if ($current === null)
                <p class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</p>
            @else
                <p class="m-0">{{ $current['title'] }}@if ($current['department'] !== null) · {{ $current['department'] }}@endif</p>
            @endif
            @if ($positions['rows'] !== [])
                <h4 class="mt-3 mb-1 text-[13px] text-muted">{{ __('people.staff.position.history') }}</h4>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead><tr>
                            <th scope="col">{{ __('people.staff.position.title_label') }}</th>
                            <th scope="col">{{ __('people.staff.position.department') }}</th>
                            <th scope="col">{{ __('people.staff.effective_from') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($positions['rows'] as $row)
                                <tr>
                                    <td>{{ $row['title'] }}@if ($row['id'] === $positions['current']) <span class="ui-pill">{{ __('people.staff.in_force') }}</span>@endif</td>
                                    <td>{{ $row['department'] ?? '' }}</td>
                                    <td>{{ $row['from'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($bankAccounts !== null)
            <section class="border-t border-line pt-4">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="m-0 text-[15px]">{{ __('people.staff.bank.title') }}</h3>
                    @if ($bankUrl !== null)
                        <a href="{{ $bankUrl }}" class="ui-btn">{{ __('people.staff.change') }}</a>
                    @endif
                </div>
                @php($current = collect($bankAccounts['rows'])->firstWhere('id', $bankAccounts['current']))
                @if ($current === null)
                    <p class="m-0 text-muted">{{ __('people.staff.nothing_recorded') }}</p>
                @else
                    <p class="m-0">{{ $current['bank'] }} · {{ $current['account'] }}</p>
                @endif
                @if ($bankAccounts['rows'] !== [])
                    <h4 class="mt-3 mb-1 text-[13px] text-muted">{{ __('people.staff.bank.history') }}</h4>
                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <thead><tr>
                                <th scope="col">{{ __('people.staff.bank.bank') }}</th>
                                <th scope="col">{{ __('people.staff.bank.account_no') }}</th>
                                <th scope="col">{{ __('people.staff.effective_from') }}</th>
                            </tr></thead>
                            <tbody>
                                @foreach ($bankAccounts['rows'] as $row)
                                    <tr>
                                        <td>{{ $row['bank'] }}@if ($row['id'] === $bankAccounts['current']) <span class="ui-pill">{{ __('people.staff.in_force') }}</span>@endif</td>
                                        <td>{{ $row['account'] }}</td>
                                        <td>{{ $row['from'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        @if ($documents !== null)
            <section class="border-t border-line pt-4">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="m-0 text-[15px]">{{ __('people.staff.document.title') }}</h3>
                    <a href="{{ $documentUrl }}" class="ui-btn">{{ __('people.staff.document.add') }}</a>
                </div>
                @if ($documents === [])
                    <p class="m-0 text-muted">{{ __('people.staff.document.none') }}</p>
                @else
                    <div class="ui-table-wrap">
                        <table class="ui-table">
                            <thead><tr>
                                <th scope="col">{{ __('people.staff.document.title_label') }}</th>
                                <th scope="col">{{ __('people.staff.document.kind_label') }}</th>
                                <th scope="col">{{ __('people.staff.document.expires_on') }}</th>
                                <th scope="col">{{ __('people.staff.document.uploaded_on') }}</th>
                                <th scope="col"><span class="sr-only">{{ __('ui.table.actions') }}</span></th>
                            </tr></thead>
                            <tbody>
                                @foreach ($documents as $row)
                                    <tr wire:key="document-{{ $row['id'] }}">
                                        <td class="break-words">{{ $row['title'] }}</td>
                                        <td>{{ $row['kind'] }}</td>
                                        <td>
                                            @if ($row['expires'] !== null)
                                                @if ($row['expired'])
                                                    <span class="text-bad">{{ $row['expires'] }}</span> <span class="sr-only">{{ __('people.staff.document.expired') }}</span>
                                                @else
                                                    {{ $row['expires'] }}
                                                @endif
                                            @endif
                                        </td>
                                        <td>{{ $row['uploaded'] }}</td>
                                        <td class="whitespace-nowrap text-right">
                                            <button type="button" class="ui-btn" wire:click="download('{{ $row['id'] }}')">{{ __('people.staff.document.download') }}</button>
                                            <button type="button" class="ui-btn ui-btn-danger" wire:click="askVoidOf('{{ $row['id'] }}')">{{ __('people.staff.document.void') }}</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif
    </div>

    <x-ui::void-dialog :asking="$asking" :message="__('people.staff.document.void_confirm')" :label="__('people.staff.document.void')" />
</div>
