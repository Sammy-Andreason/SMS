<?php

declare(strict_types=1);

namespace Tests\Fixtures\Ui;

use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;

/**
 * A probe module's source links (SourceLinksTest): each source type names a target that SourceLinks must refuse or
 * mend. `probe.unguarded` leads to a route with no `can:`; `probe.school` tries to set the school itself;
 * `probe.foreign` names another module's route; `probe.own` is a proper link.
 */
final class FixtureSourceLink implements SourceLink
{
    public function links(array $idsByType): array
    {
        $links = [];
        foreach ($idsByType as $type => $ids) {
            foreach ($ids as $id) {
                $target = match ($type) {
                    'probe.unguarded' => new LinkTarget('probe.unguarded', [], 'Unguarded'),
                    'probe.school' => new LinkTarget('probe.guarded', ['school' => 'another-school', 'thing' => $id], 'Guarded'),
                    'probe.foreign' => new LinkTarget('fees.payments.receipt', ['payment' => $id], 'Someone else\'s'),
                    'probe.own' => new LinkTarget('probe.guarded', ['thing' => $id], 'Guarded'),
                    default => null,
                };
                if ($target !== null) {
                    $links[$type][$id] = $target;
                }
            }
        }

        return $links;
    }
}
