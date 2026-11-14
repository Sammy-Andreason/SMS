<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * The 20 dzongkhags of Bhutan (owner decision O23): fixed reference data for a student's present and permanent
 * address (ARCHITECTURE 3.7, 3.15). Values are stable snake_case; the label is `people.dzongkhag.<value>`.
 */
enum Dzongkhag: string
{
    case Bumthang = 'bumthang';
    case Chhukha = 'chhukha';
    case Dagana = 'dagana';
    case Gasa = 'gasa';
    case Haa = 'haa';
    case Lhuentse = 'lhuentse';
    case Mongar = 'mongar';
    case Paro = 'paro';
    case Pemagatshel = 'pemagatshel';
    case Punakha = 'punakha';
    case SamdrupJongkhar = 'samdrup_jongkhar';
    case Samtse = 'samtse';
    case Sarpang = 'sarpang';
    case Thimphu = 'thimphu';
    case Trashigang = 'trashigang';
    case TrashiYangtse = 'trashi_yangtse';
    case Trongsa = 'trongsa';
    case Tsirang = 'tsirang';
    case WangduePhodrang = 'wangdue_phodrang';
    case Zhemgang = 'zhemgang';

    /** The dzongkhag a cell names, by its code or its name in any case ("Samdrup Jongkhar", "samdrup-jongkhar"). */
    public static function fromInput(string $value): ?self
    {
        $value = trim($value);
        $case = self::tryFrom(mb_strtolower((string) preg_replace('/[\s\-]+/u', '_', $value)));
        if ($case !== null) {
            return $case;
        }

        foreach (self::cases() as $candidate) {
            if (mb_strtolower($candidate->label()) === mb_strtolower($value)) {
                return $candidate;
            }
        }

        return null;
    }

    public function labelKey(): string
    {
        return 'people.dzongkhag.'.$this->value;
    }

    public function label(): string
    {
        return __($this->labelKey());
    }
}
