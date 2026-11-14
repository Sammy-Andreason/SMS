<x-ui::field.text name="details.firstName" :label="__('people.students.field.first_name')" required />
<x-ui::field.text name="details.lastName" :label="__('people.students.field.last_name')" required />
<x-ui::field.text name="details.admissionNo" :label="__('people.students.field.admission_no')" required />
<x-ui::field.date name="details.dateOfBirth" :label="__('people.students.field.date_of_birth')" />
<x-ui::field.select name="details.gender" :label="__('people.students.field.gender')" :options="$genders" />
<x-ui::field.text name="details.nationality" :label="__('people.students.field.nationality')" />
<x-ui::field.text name="details.cid" :label="__('people.students.field.cid')" :hint="__('people.students.cid_hint')" />
<x-ui::field.text name="details.passportNo" :label="__('people.students.field.passport_no')" />
<x-ui::field.text name="details.emisCode" :label="__('people.students.field.emis_code')" />
<x-ui::field.text name="details.religion" :label="__('people.students.field.religion')" />
<x-ui::field.text name="details.homeLanguage" :label="__('people.students.field.home_language')" />
<x-ui::field.email name="details.email" :label="__('people.students.field.email')" />
<x-ui::field.phone name="details.phone" :label="__('people.students.field.phone')" />
<x-ui::field.toggle name="details.loginEnabled" :label="__('people.students.field.login_enabled')" :hint="__('people.students.login_hint')" full />
