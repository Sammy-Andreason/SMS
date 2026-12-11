<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Marks a website message handled (website plan W11), with a note of what was done (required, up to NOTE_MAX
 * characters), who did it and when; audited. Once handled a message never changes again (the table freezes it), so a
 * second mark is refused in words. Decided from the row under its lock. Needs website.manage.
 */
final readonly class MarkMessageHandled
{
    public const int NOTE_MAX = 500;

    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsiteMessage $message, string $note): WebsiteMessage
    {
        $this->current->require();
        $userId = AccessContext::require(WebsitePermission::MANAGE)->userId;

        $note = trim($note);
        if ($note === '') {
            throw new FieldError('note', 'website.messages.note_required');
        }
        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new FieldError('note', 'website.messages.note_too_long', ['max' => (string) self::NOTE_MAX]);
        }

        return Transactions::run(function () use ($message, $note, $userId): WebsiteMessage {
            $message->setRawAttributes(WebsiteMessage::query()->lockForUpdate()->findOrFail($message->id)->getAttributes(), sync: true);
            if ($message->isHandled()) {
                throw new FieldError('note', 'website.messages.already_handled');
            }

            $message->handled_at = now()->toImmutable();
            $message->handled_by_user_id = $userId;
            $message->handled_note = $note;
            $message->save();

            return $message;
        });
    }
}
