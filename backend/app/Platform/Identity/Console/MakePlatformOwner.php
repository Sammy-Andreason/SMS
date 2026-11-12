<?php

declare(strict_types=1);

namespace App\Platform\Identity\Console;

use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates or flags a platform owner. The operator vouches for the contacts, so they are written verified.
 * The only global identity write outside OTP; console only. Safe to re-run.
 */
final class MakePlatformOwner extends Command
{
    protected $signature = 'sms:make-owner {name : Display name for a new owner} {--email= : Email address} {--phone= : Bhutan mobile number}';

    protected $description = 'Create or flag a platform owner with verified contacts';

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

        if ($identifiers === []) {
            $this->components->error(__('identity.owner.contact_required'));

            return self::INVALID;
        }

        $ownerIds = UserIdentifier::query()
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
