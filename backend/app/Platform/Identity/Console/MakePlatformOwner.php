<?php

declare(strict_types=1);

namespace App\Platform\Identity\Console;

use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\SmsSwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * Creates or flags a platform owner. The operator vouches for the contacts, so they are written verified.
 * The only global identity write outside OTP; console only. Safe to re-run. An unverified claim on one of
 * the contacts is reassigned to the owner, never trusted: its holder does not become the owner.
 */
final class MakePlatformOwner extends Command
{
    protected $name = 'sms:make-owner';

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription(__('identity.owner.description'));
        $this->addArgument('name', InputArgument::REQUIRED, __('identity.owner.name_argument'));
        $this->addOption('email', null, InputOption::VALUE_REQUIRED, __('identity.owner.email_option'));
        $this->addOption('phone', null, InputOption::VALUE_REQUIRED, __('identity.owner.phone_option'));
    }

    public function handle(): int
    {
        $identifiers = [];

        foreach (['email' => IdentifierType::Email, 'phone' => IdentifierType::Phone] as $option => $type) {
            $raw = $this->option($option);

            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }

            $identifier = Identifier::parse($raw);

            if ($identifier === null || $identifier->type !== $type) {
                $this->components->error(__('identity.owner.invalid_contact', ['option' => "--{$option}"]));

                return self::INVALID;
            }

            $identifiers[] = $identifier;
        }

        // Signing in needs an email, unless the platform sends SMS.
        if ($identifiers === [] || ($identifiers[0]->type !== IdentifierType::Email && ! SmsSwitch::on())) {
            $this->components->error(__('identity.owner.contact_required'));

            return self::INVALID;
        }

        // Only proved contacts identify an owner; an unproved claim is taken over below, never trusted.
        $ownerIds = UserIdentifier::query()
            ->whereNotNull('verified_at')
            ->where(function ($query) use ($identifiers): void {
                foreach ($identifiers as $identifier) {
                    $query->orWhere(fn ($q) => $q->where('type', $identifier->type)->where('value', $identifier->value));
                }
            })
            ->distinct()
            ->pluck('user_id');

        if ($ownerIds->count() > 1) {
            $this->components->error(__('identity.owner.contacts_split'));

            return self::FAILURE;
        }

        $ownerId = $ownerIds->first();
        $name = $this->argument('name');

        $user = DB::transaction(function () use ($ownerId, $identifiers, $name): User {
            $user = is_string($ownerId)
                ? User::query()->whereKey($ownerId)->firstOrFail()
                : User::query()->create(['display_name' => $name]);

            $user->forceFill(['is_platform_owner' => true])->save();

            foreach ($identifiers as $identifier) {
                $row = UserIdentifier::query()->firstOrNew(['type' => $identifier->type, 'value' => $identifier->value]);
                $row->user_id = $user->id;
                $row->verified_at ??= now();
                $row->save();
            }

            return $user;
        });

        $this->components->info(__('identity.owner.done', ['id' => $user->id]));

        return self::SUCCESS;
    }
}
