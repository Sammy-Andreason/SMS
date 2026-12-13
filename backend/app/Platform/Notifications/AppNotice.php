<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

/**
 * What one Notifier::notify() says. The title and body are the inbox's (they may name the child) and the email's
 * text; they are never pushed (a push carries a fixed title and body, S9). `targetKind` is a stable key the app
 * routes on (`attendance.day`, `attendance.child_leave`, `discipline.note`) and `targetId` the record it opens, which
 * is also the push's `record_id`. `emailSubject` is a fixed line naming no child (S14), required when the type names
 * email.
 */
final readonly class AppNotice
{
    public function __construct(
        public string $title,
        public string $body,
        public string $targetKind,
        public ?string $targetId = null,
        public ?string $studentId = null,
        public ?string $emailSubject = null,
    ) {}
}
