<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** A money account a picker may offer (where a payment is received, a refund paid from): id, code, name and kind. */
final readonly class MoneyAccountOption
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public MoneyKind $kind,
    ) {}

    /** What a picker shows for it: its name, as the school named it (`Bank of Bhutan current`), with no code. */
    public function label(): string
    {
        return $this->name;
    }

    /**
     * label() of each option, by id, in the options' order (what a picker offers: MoneyAccounts::list() of a kind).
     *
     * @param  list<self>  $options
     * @return array<string, string>
     */
    public static function labels(array $options): array
    {
        $labels = [];
        foreach ($options as $option) {
            $labels[$option->id] = $option->label();
        }

        return $labels;
    }
}
