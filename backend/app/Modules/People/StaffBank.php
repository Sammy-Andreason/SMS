<?php

declare(strict_types=1);

namespace App\Modules\People;

/** The bank a staff member's salary account is with (ruling T9): one of Bhutan's six banks. */
enum StaffBank: string
{
    case BankOfBhutan = 'bob';
    case BhutanNationalBank = 'bnb';
    case DrukPnbBank = 'dpnb';
    case TBank = 'tbank';
    case BhutanDevelopmentBank = 'bdbl';
    case DkBank = 'dkbank';

    public function label(): string
    {
        return __('people.staff.bank.name.'.$this->value);
    }

    /**
     * Every case, labelled, as a form's select offers them.
     *
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $bank) {
            $options[$bank->value] = $bank->label();
        }

        return $options;
    }
}
