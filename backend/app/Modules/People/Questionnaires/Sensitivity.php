<?php

declare(strict_types=1);

namespace App\Modules\People\Questionnaires;

/**
 * Who may see a questionnaire section's answers (owner decision O21, ARCHITECTURE 3.15): health (encrypted, read
 * only through HealthAccess), partnership (the school admin and the principal), profile (anyone who may view the
 * student).
 */
enum Sensitivity: string
{
    case Health = 'health';
    case Partnership = 'partnership';
    case Profile = 'profile';
}
