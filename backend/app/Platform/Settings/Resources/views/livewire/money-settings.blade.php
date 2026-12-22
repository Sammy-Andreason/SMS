{{--
    The money settings ($groups: each module's name and fields, each with its name, type, label and whether it may be
    left blank, not set), saved together;
    and $links, the modules' own screens for money settings that need more checks (each a url and a label).
--}}
<div class="flex flex-col gap-5">
    <x-ui::page-header :eyebrow="__('settings.eyebrow')" :title="__('settings.money.title')" :subtitle="__('settings.money.subtitle')" />

    <x-ui::tabs :tabs="$tabs['tabs']" :labels="$tabs['labels']" :urls="$tabs['urls']" current="money" :label="__('settings.tabs.label')" />

    <x-ui::flash />

    @if ($links !== [])
        <nav class="ui-panel flex flex-col gap-2" aria-labelledby="money-settings-elsewhere">
            <h2 id="money-settings-elsewhere" class="m-0 text-[18px]">{{ __('settings.money.elsewhere') }}</h2>
            <ul class="m-0 flex list-none flex-col gap-1 p-0">
                @foreach ($links as $link)
                    <li><a href="{{ $link['url'] }}" class="text-accent hover:underline">{{ $link['label'] }}</a></li>
                @endforeach
            </ul>
        </nav>
    @endif

    @if ($groups === [])
        <x-ui::empty-state :title="__('settings.money.none_title')" :body="__('settings.money.none_body')" />
    @else
        <div class="ui-panel">
            <x-ui::form submit="save" :submit-label="__('settings.money.save')">
                @foreach ($groups as $group)
                    <h2 class="col-span-full mt-2 mb-0 text-[18px]">{{ $group['name'] }}</h2>
                    @foreach ($group['fields'] as $field)
                        @switch($field['type'])
                            @case('money')
                                @if ($field['nullable'])
                                    <x-ui::field.money :name="$field['name']" :label="$field['label']" :placeholder="__('settings.money.not_set')" />
                                @else
                                    <x-ui::field.money :name="$field['name']" :label="$field['label']" required />
                                @endif
                                @break
                            @case('bool')
                                <x-ui::field.toggle :name="$field['name']" :label="$field['label']" />
                                @break
                            @default
                                <x-ui::field.text :name="$field['name']" :label="$field['label']" required />
                        @endswitch
                    @endforeach
                @endforeach
            </x-ui::form>
        </div>
    @endif
</div>
