{{--
    The student import: the template and the upload, then the import's state ($import, polled while a job works on
    it), its errors by row, or its summary and the import button (confirm dialog). Rows are built by the component.
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('people.import.eyebrow')" :title="__('people.import.title')" :subtitle="__('people.import.subtitle')">
        <x-slot:actions>
            <button type="button" class="ui-btn" wire:click="downloadTemplate">{{ __('people.import.template') }}</button>
        </x-slot:actions>
    </x-ui::page-header>

    <div class="ui-panel flex flex-col gap-3">
        <p class="m-0 text-muted">{{ __('people.import.template_hint', ['max' => \App\Modules\People\Import\StudentSheetReader::MAX_ROWS]) }}</p>
        <x-ui::form submit="checkFile" :submit-label="__('people.import.upload')">
            @php($field = \App\Platform\Ui\FieldId::of('file', null, $errors))
            <x-ui::field.frame name="file" :label="__('people.import.file')" :field="$field" required full>
                <input type="file" id="{{ $field->id }}" class="ui-input" wire:model="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    @error('file') aria-invalid="true" aria-describedby="{{ $field->id }}-error" @enderror>
            </x-ui::field.frame>
        </x-ui::form>
    </div>

    @if ($import !== null)
        @php($students = $import->studentCount())
        <section class="ui-panel flex flex-col gap-4" aria-live="polite" @if ($import->status->inProgress()) wire:poll.5s @endif wire:key="import-{{ $import->id }}">
            @if ($import->status->inProgress())
                <p class="ui-note m-0" role="status">{{ __($import->status === \App\Modules\People\StudentImportStatus::Committing ? 'people.import.committing' : 'people.import.validating') }}</p>
            @elseif ($import->isCommitted())
                <p class="ui-note ui-note-good m-0" role="status">{{ trans_choice('people.import.committed', $students, ['count' => $students]) }}</p>
            @elseif ($import->isFailed())
                <p class="ui-note ui-note-bad m-0" role="alert">{{ __('people.import.failed') }}</p>
            @elseif ($import->isReady())
                <p class="ui-note m-0" role="status">{{ __('people.import.ready') }}</p>
                <p class="m-0">{{ __('people.import.summary', ['students' => $students, 'new' => $import->summary['guardians_new'] ?? 0, 'reused' => $import->summary['guardians_reused'] ?? 0]) }}</p>
                @error('formError')
                    <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
                @enderror
                <div>
                    <button type="button" class="ui-btn ui-btn-primary" wire:click="askCommit">{{ trans_choice('people.import.commit', $students, ['count' => $students]) }}</button>
                </div>
            @endif

            @if ($errorRows !== [])
                <h2 class="m-0 text-[17px]">{{ __('people.import.errors') }}</h2>
                <div class="ui-table-wrap">
                    <table class="ui-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('people.import.row') }}</th>
                                <th scope="col">{{ __('people.import.messages') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($errorRows as $row => $messages)
                                <tr wire:key="error-row-{{ $row }}">
                                    <td>{{ $row }}</td>
                                    <td>
                                        <ul class="m-0 flex list-none flex-col gap-1 p-0">
                                            @foreach ($messages as $message)
                                                <li>{{ $message }}</li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($moreErrors > 0)
                    <p class="m-0 text-muted">{{ __('people.import.more', ['count' => $moreErrors]) }}</p>
                @endif
            @endif
        </section>
    @endif

    @if ($confirming && $import?->isReady())
        <x-ui::confirm-dialog :message="__('people.import.commit_confirm', ['count' => $import->studentCount()])" confirm="confirmImport" cancel="cancelCommit"
            :confirm-label="trans_choice('people.import.commit', $import->studentCount(), ['count' => $import->studentCount()])" />
    @endif
</div>
