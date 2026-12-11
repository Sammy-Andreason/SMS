<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;

/**
 * Writes a person of Our People (website plan W10): a new one, last in $group, or $person as they are now (moved to
 * $group, last there, when it is another group). The name is trimmed, up to MAX_NAME characters; blank is none, and
 * a person with no name is hidden from the public. The role is required, up to MAX_ROLE.
 *
 * The photo: a new file replaces it (stored by UploadPhoto, its description the name, else the role); `remove_photo`
 * takes it off; either way the old photo is withdrawn and its row deleted (DeletePhoto) once the person no longer
 * points at it. The photo a person keeps has public copies exactly while they have a name: naming them publishes it,
 * clearing the name withdraws it (the photo stays theirs). Everything is checked before any lock; the rows are then
 * locked group first, then the person, then the photo, and decided as stored. Needs website.manage.
 */
final readonly class SavePerson
{
    public const int MAX_NAME = 120;

    public const int MAX_ROLE = 120;

    public function __construct(
        private CurrentSchool $current,
        private UploadPhoto $uploadPhoto,
        private DeletePhoto $deletePhoto,
        private PublicPhotos $publicPhotos,
    ) {}

    /**
     * @param  array{name: ?string, role: string, photo: ?UploadedFile, remove_photo: bool}  $input
     */
    public function handle(?WebsitePerson $person, WebsitePeopleGroup $group, array $input): WebsitePerson
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $name = FieldInput::text($input['name'], new FieldError('name', 'website.people.name_too_long'), self::MAX_NAME);
        $role = FieldInput::text($input['role'], new FieldError('role', 'website.people.role_too_long'), self::MAX_ROLE)
            ?? throw new FieldError('role', 'website.people.role_required');

        return Transactions::run(function () use ($person, $group, $input, $name, $role): WebsitePerson {
            WebsitePeopleGroup::query()->lockForUpdate()->findOrFail($group->id);
            $stored = $person === null ? new WebsitePerson : WebsitePerson::query()->lockForUpdate()->findOrFail($person->id);
            $old = $stored->photo_id === null ? null : WebsitePhoto::query()->lockForUpdate()->findOrFail($stored->photo_id);

            if (! $stored->exists || $stored->group_id !== $group->id) {
                $last = WebsitePerson::query()->where('group_id', $group->id)->max('position');
                $stored->group_id = $group->id;
                $stored->position = (is_numeric($last) ? (int) $last : 0) + 1;
            }
            $stored->name = $name;
            $stored->role = $role;

            $new = $input['photo'] === null ? null : $this->upload($input['photo'], $name ?? $role);
            $kept = $new ?? ($input['remove_photo'] ? null : $old);
            $stored->photo_id = $kept?->id;
            $stored->save();

            // Only once the person no longer points at it (their foreign key would refuse the delete).
            if ($old !== null && $kept?->id !== $old->id) {
                $this->deletePhoto->handle($old);
            }
            if ($kept !== null && $name !== null) {
                $this->publicPhotos->publish($kept);
            } elseif ($kept !== null && $kept->public) {
                $this->publicPhotos->withdraw($kept);
            }

            $person?->setRawAttributes($stored->getAttributes(), sync: true);

            return $person ?? $stored;
        });
    }

    /** The person's photo, the store's refusals shown on the photo field. */
    private function upload(UploadedFile $file, string $alt): WebsitePhoto
    {
        try {
            return $this->uploadPhoto->handle($file, mb_substr($alt, 0, 255));
        } catch (FieldError $e) {
            throw match ($e->messageKey) {
                'files.not_an_image' => new FieldError('photo', 'files.not_an_image'),
                'files.too_large' => new FieldError('photo', 'files.too_large'),
                'files.image_too_large' => new FieldError('photo', 'files.image_too_large'),
                'files.unreadable' => new FieldError('photo', 'files.unreadable'),
                default => $e,
            };
        }
    }
}
