<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Modules\ModuleList;
use LogicException;

/** One notification type a module registered in its manifest (`notifications`), with its channels in order. */
final readonly class NotificationType
{
    /**
     * @param  list<Channel>  $channels
     */
    private function __construct(public string $key, public array $channels) {}

    /** An unregistered type is a programming error, so it throws. */
    public static function named(string $key): self
    {
        $module = explode('.', $key, 2)[0];
        $definition = app(ModuleList::class)->manifest($module)->notifications[$key] ?? null;

        if ($definition === null) {
            throw new LogicException("No module registers the notification type [{$key}].");
        }

        return new self($key, array_map(Channel::from(...), $definition['channels']));
    }

    public function uses(Channel $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }
}
