<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/**
 * The pilot school's 2027 admission questionnaire (docs/admission/, kept out of the repository), plus the
 * admission form's allergy note:
 *  - Health (encrypted): the allergies, and Part A: learning support, health, medication, personal-care
 *    sensitivities and emotional well-being. Part A's privacy acknowledgement is the response's acknowledged_by
 *    and acknowledged_on, not a question.
 *  - Partnership: Part B, communication, expectations, feedback and optional contributions.
 *  - Profile: Part C, learning goals, comfort and routines, favourites, food, the preschool (ECCD) routines, and
 *    anything else.
 * Each "if other, please specify" and "if yes, please describe" is its own text question beside the choice.
 */
final class Nps2027 extends Definition
{
    public const string KEY = 'nps-2027';

    public function key(): string
    {
        return self::KEY;
    }

    public function labelPrefix(): string
    {
        return 'people.questionnaire.nps_2027';
    }

    public function allergyQuestion(): array
    {
        return ['allergies', 'details'];
    }

    protected function define(): array
    {
        $updateMethods = ['facilitator_meetings', 'written_reports', 'email', 'school_platform', 'phone_calls', 'other'];
        $feedbackMethods = ['online_form', 'email', 'facilitator_meeting', 'phone_call', 'in_person', 'other'];

        return [
            // The admission form's section A.
            new Section('allergies', Sensitivity::Health, [
                Question::text('details'),
            ]),
            // Part A.
            new Section('learning_support', Sensitivity::Health, [
                Question::choice('need', Question::YES_NO_DISCUSS),
                Question::text('details'),
            ]),
            new Section('health', Sensitivity::Health, [
                Question::choice('condition', Question::YES_NO_DISCUSS),
                Question::text('condition_details'),
                Question::choice('medication', Question::YES_NO),
                Question::text('medication_details'),
                Question::choice('product_sensitivity', Question::YES_NO),
                Question::text('product_sensitivity_details'),
            ]),
            new Section('well_being', Sensitivity::Health, [
                Question::text('upsets_and_reassurance'),
                Question::text('inclusion_support'),
            ]),
            // Part B.
            new Section('communication', Sensitivity::Partnership, [
                Question::choice('update_frequency', ['weekly', 'monthly', 'termly', 'scheduled_meetings', 'as_needed', 'other']),
                Question::text('update_frequency_other'),
                Question::multiChoice('methods', $updateMethods),
                Question::text('methods_other'),
                Question::text('same_day_concerns'),
            ]),
            new Section('expectations', Sensitivity::Partnership, [
                Question::text('main_expectations'),
                Question::text('timing_and_services'),
                Question::choice('explain_policies', Question::YES_NO),
                Question::text('explain_policies_details'),
                Question::text('choice_reasons'),
            ]),
            new Section('feedback', Sensitivity::Partnership, [
                Question::choice('frequency', ['as_needed', 'monthly', 'termly', 'yearly', 'other']),
                Question::text('frequency_other'),
                Question::multiChoice('methods', $feedbackMethods),
                Question::text('methods_other'),
                Question::text('suggestions'),
            ]),
            new Section('contributions', Sensitivity::Partnership, [
                Question::choice('share_skill', Question::YES_NO_POSSIBLY),
                Question::text('share_skill_details'),
                Question::choice('community_link', Question::YES_NO_POSSIBLY),
                Question::text('community_link_details'),
                Question::choice('business', Question::YES_NO_POSSIBLY),
                Question::text('business_details'),
            ]),
            // Part C.
            new Section('learning_goals', Sensitivity::Profile, [
                Question::text('goals'),
            ]),
            new Section('comfort', Sensitivity::Profile, [
                Question::text('comfort_and_settling'),
                Question::text('routines'),
            ]),
            new Section('favourites', Sensitivity::Profile, [
                Question::text('favourites'),
            ]),
            new Section('food', Sensitivity::Profile, [
                Question::text('preferences'),
                Question::choice('water_reminders', Question::YES_NO),
                Question::text('water_guidance'),
            ]),
            new Section('eccd', Sensitivity::Profile, [
                Question::text('toileting'),
                Question::text('drop_off_time'),
                Question::text('pick_up_time'),
                Question::choice('rest_preference', ['nap', 'quiet_rest', 'no_nap', 'discuss']),
                Question::text('rest_routine'),
            ]),
            new Section('anything_else', Sensitivity::Profile, [
                Question::text('anything_else'),
            ]),
        ];
    }
}
