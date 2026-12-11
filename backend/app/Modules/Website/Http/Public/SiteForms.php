<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Actions\ReceiveMessage;
use App\Modules\Website\MessageKind;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Platform\Http\FieldError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The public forms (website plan W11): the Admissions page's enquiry (`POST /admissions/enquiry`) and the Contact
 * page's message (`POST /contact`), behind `throttle:website.forms` and LimitFormBody, with CSRF (the web group).
 * Plain posts, so they work with JavaScript off. Every field's problem goes back to the form at once, with what was
 * typed; a sent message goes back to the form with the thank-you line. The way back is the page's own address plus the
 * form's anchor, never the Referer. A filled honeypot (HONEYPOT) is answered exactly as a sent message.
 */
final readonly class SiteForms
{
    /** The honeypot field (N24): hidden off-screen, a name no browser fills by itself. */
    public const string HONEYPOT = 'office_note';

    /** The session key the thank-you line is flashed under, holding the kind sent. */
    public const string SENT = 'website.form.sent';

    /** Each form's fields, as the visitor's input is kept for the form when it comes back. */
    private const array FIELDS = ['name', 'reach', 'child_name', 'grade', 'message'];

    public function enquiry(Request $request, SiteContext $site, ReceiveMessage $receive): RedirectResponse
    {
        return self::receive(MessageKind::Enquiry, (new SiteUrls($site))->to('admissions').'#inquiry', $request, $receive);
    }

    public function contact(Request $request, SiteContext $site, ReceiveMessage $receive): RedirectResponse
    {
        return self::receive(MessageKind::Contact, (new SiteUrls($site))->to('contact').'#message', $request, $receive);
    }

    private static function receive(MessageKind $kind, string $back, Request $request, ReceiveMessage $receive): RedirectResponse
    {
        $input = [
            'name' => self::field($request, 'name'),
            'reach' => self::field($request, 'reach'),
            'child_name' => self::field($request, 'child_name'),
            'grade' => self::field($request, 'grade'),
            'message' => self::field($request, 'message'),
        ];

        [$problems] = ReceiveMessage::check($kind, $input);
        if ($problems !== []) {
            return redirect()->to($back)
                ->withErrors(array_map(fn (FieldError $problem): string => $problem->message(), $problems))
                ->withInput(array_map(fn (string $value): string => mb_check_encoding($value, 'UTF-8') ? $value : '', array_intersect_key($input, array_flip(self::FIELDS))));
        }

        // The framework has trimmed every field already (TrimStrings), so blanks alone are an empty honeypot.
        $receive->handle($kind, $input, suspectedSpam: self::field($request, self::HONEYPOT) !== '');

        return redirect()->to($back)->with(self::SENT, $kind->value);
    }

    /** A posted field as text: anything but a string (an array, nothing) is empty. */
    private static function field(Request $request, string $name): string
    {
        // all(), not get(): Symfony's get() throws on an array.
        $value = $request->request->all()[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}
