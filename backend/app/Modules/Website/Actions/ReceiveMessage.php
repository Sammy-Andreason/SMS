<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\MessageKind;
use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Phone;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;

/**
 * Keeps a message a visitor sent from the school's website (website plan W11): an admission enquiry or a contact
 * message, in the current school (the one the request's address names). No sign-in and no permission: the public
 * forms call it, behind their throttle and body limit. The one write a visitor can make.
 *
 * `reach` with an `@` is an email (Identifier::normalizeEmail), else a phone (Phone::normalizeAny). A suspected spam
 * message (the honeypot was filled, N24) is kept and queues nothing. Otherwise an email notice goes to the site's
 * published contact email, unless the site has none or NOTICES_PER_HOUR notices already went out in the last hour for
 * the school: the message is then kept with `noticed` false. The subject is fixed text plus the kind; nothing the
 * visitor typed goes into a header.
 */
final readonly class ReceiveMessage
{
    /** At most this many email notices an hour per school; later messages are kept, not emailed. */
    public const int NOTICES_PER_HOUR = 30;

    /** The longest each field may be, in characters. */
    public const array MAX = ['name' => 120, 'reach' => 254, 'child_name' => 120, 'grade' => 40, 'message' => 2000];

    public function __construct(private CurrentSchool $current, private Notifier $notifier, private PublicSite $site) {}

    /**
     * @param  array{name: string, reach: string, child_name: ?string, grade: ?string, message: string}  $input
     */
    public function handle(MessageKind $kind, array $input, bool $suspectedSpam = false): WebsiteMessage
    {
        $school = $this->current->require();
        [$problems, $clean] = self::check($kind, $input);

        if ($problems !== []) {
            throw $problems[array_key_first($problems)];
        }

        return Transactions::run(function () use ($kind, $clean, $suspectedSpam, $school): WebsiteMessage {
            $siteEmail = Identifier::normalizeEmail($this->site->page(PageKey::Site)->text('email'));
            $noticed = ! $suspectedSpam && $siteEmail !== null && WebsiteMessage::query()
                ->where('noticed', true)
                ->where('created_at', '>=', now()->subHour())
                ->count() < self::NOTICES_PER_HOUR;

            $message = WebsiteMessage::query()->create([
                'kind' => $kind,
                ...$clean,
                'noticed' => $noticed,
                'suspected_spam' => $suspectedSpam,
            ]);

            if ($noticed) {
                $this->notifier->email(
                    'website.new_message',
                    new Recipient('school', $school->id, email: $siteEmail),
                    $kind->noticeSubject(),
                    self::noticeText($school, $message),
                );
            }

            return $message;
        });
    }

    /**
     * Every field's problem (field => FieldError, in the form's order), and the input as it is kept: single-line fields
     * with their runs of white space made one space, the message with its line breaks; control characters dropped;
     * the reach split into `email` or `phone`; the child's fields null for a contact message.
     *
     * @param  array{name: string, reach: string, child_name: ?string, grade: ?string, message: string}  $input
     * @return array{array<string, FieldError>, array{name: string, email: ?string, phone: ?string, child_name: ?string, grade: ?string, message: string}}
     */
    public static function check(MessageKind $kind, array $input): array
    {
        $problems = [];
        $enquiry = $kind === MessageKind::Enquiry;
        $fields = $enquiry ? ['name', 'reach', 'child_name', 'grade', 'message'] : ['name', 'reach', 'message'];
        $values = ['name' => '', 'reach' => '', 'child_name' => '', 'grade' => '', 'message' => ''];

        foreach ($fields as $field) {
            $value = self::text((string) ($input[$field] ?? ''), oneLine: $field !== 'message');
            $values[$field] = $value ?? '';

            $problem = match (true) {
                $value === null => new FieldError($field, 'website.form.text_invalid'),
                $value === '' => new FieldError($field, 'website.form.required'),
                mb_strlen($value) > self::MAX[$field] => new FieldError($field, 'website.form.too_long', ['max' => (string) self::MAX[$field]]),
                default => null,
            };

            if ($problem !== null) {
                $problems[$field] = $problem;
            }
        }

        $email = null;
        $phone = null;
        if (! isset($problems['reach'])) {
            if (str_contains($values['reach'], '@')) {
                $email = Identifier::normalizeEmail($values['reach']);
            } else {
                $phone = Phone::normalizeAny($values['reach']);
            }

            if ($email === null && $phone === null) {
                $problems['reach'] = new FieldError('reach', 'website.form.reach_invalid');
            }
        }

        return [$problems, [
            'name' => $values['name'],
            'email' => $email,
            'phone' => $phone,
            'child_name' => $enquiry ? $values['child_name'] : null,
            'grade' => $enquiry ? $values['grade'] : null,
            'message' => $values['message'],
        ]];
    }

    /**
     * $value as it is kept, or null when it is not UTF-8: line breaks made `\n`, control characters but the tab and the
     * line break dropped (Postgres refuses a NUL), with $oneLine every run of white space one space; trimmed.
     */
    private static function text(string $value, bool $oneLine): ?string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $value = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $value));

        return trim($oneLine ? (string) preg_replace('/\s+/u', ' ', $value) : $value);
    }

    /**
     * The notice's plain text: the kind, who sent it, how to reach them, the child and grade of an enquiry, the
     * message, and the link to the Messages list on the staff address (APP_URL), never the school's domain, where
     * staff pages do not answer.
     */
    private static function noticeText(School $school, WebsiteMessage $message): string
    {
        $lines = [
            __('website.notice.intro', ['kind' => $message->kind->label()]),
            '',
            __('website.notice.from', ['name' => $message->name]),
            __('website.notice.reach', ['reach' => $message->reach()]),
        ];

        if ($message->kind === MessageKind::Enquiry) {
            $lines[] = __('website.notice.child', ['child' => (string) $message->child_name]);
            $lines[] = __('website.notice.grade', ['grade' => (string) $message->grade]);
        }

        $lines[] = '';
        $lines[] = __('website.notice.message');
        $lines[] = $message->message;
        $lines[] = '';
        $lines[] = __('website.notice.link', ['url' => rtrim(config()->string('app.url'), '/').route('website.messages', ['school' => $school], false)]);

        return implode("\n", array_map(fn (mixed $line): string => is_string($line) ? $line : '', $lines));
    }
}
