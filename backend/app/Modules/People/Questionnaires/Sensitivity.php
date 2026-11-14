<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/**
 * Who may see a questionnaire section's answers (owner decision O21, ARCHITECTURE 3.15).
 */
enum Sensitivity: string
{
    /** Health and learning support, allergies among them: stored encrypted, read only through HealthAccess. */
    case Health = 'health';

    /** The family's expectations of the school: the school admin and the principal. */
    case Partnership = 'partnership';

    /** Goals, comfort, routines and food: anyone who may view the student. */
    case Profile = 'profile';
}
