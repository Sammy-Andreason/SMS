<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsiteMessageFactory;
use App\Modules\Website\MessageKind;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An admission enquiry or contact message from the school's website (website plan W11): kept for ever (Master, N6),
 * listed on the Messages screen, marked handled with a note (Actions\MarkMessageHandled). Written only by
 * Actions\ReceiveMessage. Exactly one of `email` and `phone` is set.
 *
 * @property string $id
 * @property string $school_id
 * @property MessageKind $kind
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $child_name
 * @property string|null $grade
 * @property string $message
 * @property bool $noticed an email notice was queued
 * @property bool $suspected_spam the honeypot was filled (N24)
 * @property CarbonImmutable|null $handled_at
 * @property string|null $handled_by_user_id
 * @property string|null $handled_note
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['kind', 'name', 'email', 'phone', 'child_name', 'grade', 'message', 'noticed', 'suspected_spam'])]
#[Classified(DataClass::Master)]
#[UseFactory(WebsiteMessageFactory::class)]
class WebsiteMessage extends Model
{
    /** @use HasFactory<WebsiteMessageFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_messages';

    /** How to reach the sender: their email, else their phone. */
    public function reach(): string
    {
        return $this->email ?? (string) $this->phone;
    }

    public function isHandled(): bool
    {
        return $this->handled_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => MessageKind::class,
            'noticed' => 'boolean',
            'suspected_spam' => 'boolean',
            'handled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
