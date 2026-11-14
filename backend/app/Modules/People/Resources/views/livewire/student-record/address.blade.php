@foreach (['present' => __('people.students.address.present'), 'permanent' => __('people.students.address.permanent')] as $kind => $heading)
    <h3 class="m-0 text-[15px] md:col-span-2">{{ $heading }}</h3>
    <x-ui::field.text name="details.{{ $kind }}Village" :label="__('people.students.field.village')" />
    <x-ui::field.text name="details.{{ $kind }}Gewog" :label="__('people.students.field.gewog')" />
    <x-ui::field.select name="details.{{ $kind }}Dzongkhag" :label="__('people.students.field.dzongkhag')" :options="$dzongkhags" />
@endforeach
