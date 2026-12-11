<?php

declare(strict_types=1);

namespace App\Modules\Website;

/**
 * What a message from the public website is (website plan W11): an admission enquiry (the Admissions page's form, with
 * the child's name and grade) or a contact message (the Contact page's form).
 */
enum MessageKind: string
{
    case Enquiry = 'enquiry';

    case Contact = 'contact';

    /** The kind's name, as the Messages list and the email notice show it. */
    public function label(): string
    {
        return (string) __('website.message_kind.'.$this->value);
    }

    /** The email notice's subject: fixed text, never anything a visitor typed. */
    public function noticeSubject(): string
    {
        return (string) __('website.notice.subject.'.$this->value);
    }
}
