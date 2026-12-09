<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\RouteAccess;

/**
 * The other modules' forms that record what a statement line shows and the books lack (plan M4, F3b): the manifests'
 * `bankLineLinks` (Fees' Record payment for money in, Payables' Pay bills for money out), read from the Platform's
 * module list, so Banking names no module and none names Banking. A link is offered for the line's direction when its
 * module is on, the viewer may open its route (RouteAccess::mayOpenOf) and holds its permission; its URL carries the
 * line's amount, date, reference and the bank's ledger account id as the form's starting values, and the line's id
 * (`line`), so the form has the document it saves matched to it (Platform\Ui\BankLines; live test M4).
 */
final readonly class BankLineLinks
{
    public function __construct(private ModuleList $modules, private RouteAccess $routes, private CurrentSchool $current) {}

    /**
     * @param  'in'|'out'  $direction
     * @param  array{line?: string, amount: string, date: string, reference: ?string, account: string}  $line  the amount as plain digits
     *                                                                                                         (`1234.50`), the date
     *                                                                                                         `Y-m-d`
     * @return list<array{url: string, label: string}>
     */
    public function for(string $direction, array $line): array
    {
        $access = AccessContext::current();
        $query = array_filter(['line' => $line['line'] ?? null, 'amount' => $line['amount'], 'date' => $line['date'], 'reference' => $line['reference'], 'account' => $line['account']], fn (?string $value): bool => $value !== null && $value !== '');
        $links = [];
        foreach ($this->modules->all as $manifest) {
            foreach ($manifest->bankLineLinks as $link) {
                if ($link['direction'] === $direction && $access !== null && $access->can($link['permission']) && $this->routes->mayOpenOf($manifest->key, $link['route'])) {
                    $links[] = [
                        'url' => route($link['route'], ['school' => $this->current->require()]).'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986),
                        'label' => (string) __($link['labelKey']),
                    ];
                }
            }
        }

        return $links;
    }
}
