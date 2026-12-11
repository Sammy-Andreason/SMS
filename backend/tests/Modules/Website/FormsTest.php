<?php

declare(strict_types=1);

use App\Modules\Website\Actions\ReceiveMessage;
use App\Modules\Website\Http\Public\LimitFormBody;
use App\Modules\Website\MessageKind;
use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * The public forms (website plan W11, N21 to N25, N27): the Admissions page's enquiry and the Contact page's message,
 * kept in the school the address names and emailed to the site's contact email; plain posts that work with JavaScript
 * off; the honeypot, the per-IP throttle, the body limit and CSRF; refusals in the site's design. Every page is asked
 * in both address modes.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

dataset('site modes', ['host', 'slug']);

/** A school with the website on and, unless $email is null, a published contact email on its site page. */
function formsSchool(string $domain = 'hillview.test', ?string $email = 'office@hillview.test'): School
{
    $school = Website::school($domain);
    if ($email !== null) {
        inSchool($school, fn () => WebsitePage::factory()->create(['key' => PageKey::Site, 'published' => ['email' => $email], 'published_at' => now()]));
    }

    return $school;
}

/**
 * The enquiry form's fields, with $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function enquiryFields(array $overrides = []): array
{
    return [...['name' => 'Sonam Dema', 'reach' => 'Sonam@Example.test', 'child_name' => 'Karma Dema', 'grade' => '6 years, Grade 1', 'message' => "Is there a bus?\nWe live near the dzong."], ...$overrides];
}

/**
 * The contact form's fields, with $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function contactFields(array $overrides = []): array
{
    return [...['name' => 'Tashi Wangdi', 'reach' => '17123456', 'message' => 'When does the new term start?'], ...$overrides];
}

/**
 * Posts $fields to $path of $school's site in $mode, from $ip (a fresh one each time when null, so the forms' throttle
 * only counts where a test means it to).
 *
 * @param  array<string, mixed>  $fields
 * @return TestResponse<Response>
 */
function postForm(School $school, string $mode, string $path, array $fields, ?string $ip = null): TestResponse
{
    /** @var int $next */
    static $next = 0;
    $next++;
    $ip ??= '198.51.100.'.($next % 250 + 1);

    return http()->withServerVariables(['REMOTE_ADDR' => $ip])->post(siteUrl($school, $mode, $path), $fields);
}

/** @return list<WebsiteMessage> the school's messages, oldest first */
function messagesOf(School $school): array
{
    return inSchool($school, fn (): array => array_values(WebsiteMessage::query()->orderBy('id')->get()->all()));
}

function deliveriesOf(School $school): int
{
    return inSchool($school, fn (): int => NotificationDelivery::query()->where('type', 'website.new_message')->count());
}

/** CSRF checking switched on in this test (the framework skips it while tests run). */
function checkCsrf(): void
{
    app()->bind(PreventRequestForgery::class, fn (Application $app): PreventRequestForgery => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

it('keeps an enquiry and queues one email notice to the site\'s contact email', function (string $mode): void {
    $school = formsSchool();
    Mail::fake();

    postForm($school, $mode, '/admissions/enquiry', enquiryFields())->assertRedirect(siteUrl($school, $mode, '/admissions').'#inquiry');

    [$message] = messagesOf($school);
    expect([$message->kind, $message->name, $message->email, $message->phone, $message->child_name, $message->grade, $message->message, $message->noticed, $message->suspected_spam])
        ->toBe([MessageKind::Enquiry, 'Sonam Dema', 'sonam@example.test', null, 'Karma Dema', '6 years, Grade 1', "Is there a bus?\nWe live near the dzong.", true, false])
        ->and(deliveriesOf($school))->toBe(1);

    // One notice to the site's email: a fixed subject, no Reply-To, the message in the text with a link to the
    // Messages list on the staff address (never the school's domain, where staff pages do not answer).
    Mail::assertSent(NoticeMail::class, 1);
    Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use ($school): bool {
        expect($mail->hasTo('office@hillview.test'))->toBeTrue()
            ->and($mail->noticeSubject)->toBe('New admission enquiry from the website')
            ->and($mail->replyTo)->toBe([])
            ->and($mail->text)->toContain('A new Admission enquiry came in', 'From: Sonam Dema', 'How to reach them: sonam@example.test', 'Child: Karma Dema', 'Age or grade: 6 years, Grade 1', "Is there a bus?\nWe live near the dzong.")
            ->toContain(rtrim(config()->string('app.url'), '/')."/s/{$school->slug}/website/messages");

        return true;
    });

    // The contact message: its own subject, and no child.
    postForm($school, $mode, '/contact', contactFields())->assertRedirect(siteUrl($school, $mode, '/contact').'#message');
    $contact = messagesOf($school)[1];
    expect([$contact->kind, $contact->phone, $contact->child_name, $contact->grade])->toBe([MessageKind::Contact, '+97517123456', null, null]);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->noticeSubject === 'New message from the website' && ! str_contains($mail->text, 'Child:'));
})->with('site modes');

it('works with JavaScript off: a plain POST stores the message and shows the thank-you line', function (string $mode): void {
    $school = formsSchool();
    Mail::fake();

    // The forms post to the site's own addresses, with no JavaScript needed: no noscript note, the thank-you line
    // not on the page until a message is sent.
    $admissions = (string) http()->get(siteUrl($school, $mode, '/admissions'))->assertOk()->getContent();
    expect($admissions)->toContain('action="'.parse_url(siteUrl($school, $mode, '/admissions/enquiry'), PHP_URL_PATH).'"', 'method="post"', 'name="child_name"', 'name="grade"', 'data-site-form');
    expect($admissions)->not->toContain('needs JavaScript', 'form-success', '—');
    $contact = (string) http()->get(siteUrl($school, $mode, '/contact'))->getContent();
    expect($contact)->toContain('action="'.parse_url(siteUrl($school, $mode, '/contact'), PHP_URL_PATH).'"', 'id="message"');
    expect($contact)->not->toContain('form-success', 'name="child_name"');

    $ip = '198.51.100.200';
    http()->followingRedirects()->withServerVariables(['REMOTE_ADDR' => $ip])->post(siteUrl($school, $mode, '/admissions/enquiry'), enquiryFields())
        ->assertOk()->assertSee('<p class="form-success" role="status">Thank you. Your inquiry has been noted.</p>', false);
    http()->followingRedirects()->withServerVariables(['REMOTE_ADDR' => $ip])->post(siteUrl($school, $mode, '/contact'), contactFields())
        ->assertOk()->assertSee('<p class="form-success" role="status">Thank you. Your message has been noted.</p>', false);
    expect(messagesOf($school))->toHaveCount(2);
})->with('site modes');

it('returns every refused field to its form, marked, under itself, with what was typed', function (string $mode): void {
    $school = formsSchool();

    $html = (string) http()->followingRedirects()->post(siteUrl($school, $mode, '/admissions/enquiry'), enquiryFields(['name' => '  ', 'reach' => 'not a number', 'grade' => str_repeat('g', 41)]))
        ->assertOk()->getContent();

    expect($html)->toContain('<input type="text" id="enquiry-name" name="name" required maxlength="120" placeholder="Your full name" value="" class="invalid" aria-invalid="true" aria-describedby="enquiry-name-error">')
        ->toContain('<span class="form-note" id="enquiry-name-error">Fill this in.</span>')
        ->toContain('value="not a number" class="invalid" aria-invalid="true"', e(__('website.form.reach_invalid')))
        ->toContain('Keep this to 40 characters or fewer.')
        // A field that was fine keeps what was typed and is not marked.
        ->toContain('id="enquiry-child_name" name="child_name" required maxlength="120" placeholder="Child&#039;s full name" value="Karma Dema">');
    expect($html)->not->toContain('form-success');
    expect(messagesOf($school))->toBe([]);
})->with('site modes');

it('refuses, never with a server error, a field sent as a list, text that is not UTF-8 and a NUL byte', function (): void {
    $school = formsSchool();

    postForm($school, 'host', '/contact', contactFields(['name' => ['a', 'b']]))->assertRedirect()->assertSessionHasErrors(['name' => 'Fill this in.']);
    postForm($school, 'host', '/contact', contactFields(['message' => "caf\xE9"]))->assertRedirect()->assertSessionHasErrors(['message' => __('website.form.text_invalid')]);
    postForm($school, 'host', '/contact', contactFields(['reach' => ['x' => '1']]))->assertRedirect()->assertSessionHasErrors('reach');
    expect(messagesOf($school))->toBe([]);

    // A NUL byte and other control characters are dropped; a name's line breaks become one space.
    postForm($school, 'host', '/contact', contactFields(['name' => "Tashi\x00\nWangdi", 'message' => "Line one\r\nLine\x07 two"]))->assertSessionHasNoErrors();
    [$message] = messagesOf($school);
    expect([$message->name, $message->message])->toBe(['Tashi Wangdi', "Line one\nLine two"]);
});

it('accepts a landline, a mobile and a number from abroad, and stores each with its country code', function (): void {
    $school = formsSchool();

    foreach (['02-322456', '17 12 34 56', '+44 20 7946 0958', '0091 98123 45678'] as $reach) {
        postForm($school, 'host', '/contact', contactFields(['reach' => $reach]))->assertSessionHasNoErrors();
    }

    expect(array_map(fn (WebsiteMessage $message): ?string => $message->phone, messagesOf($school)))
        ->toBe(['+9752322456', '+97517123456', '+442079460958', '+919812345678']);
});

it('keeps a foreign number typed without a country code as typed', function (): void {
    $school = formsSchool();

    postForm($school, 'slug', '/contact', contactFields(['reach' => '98123 45678']))->assertSessionHasNoErrors();
    // Seven digits are kept too (N23: no enquiry is turned away); letters are refused in words.
    postForm($school, 'slug', '/contact', contactFields(['reach' => '1712345']))->assertSessionHasNoErrors();
    postForm($school, 'slug', '/contact', contactFields(['reach' => 'ring me']))->assertSessionHasErrors(['reach' => __('website.form.reach_invalid')]);

    expect(array_map(fn (WebsiteMessage $message): ?string => $message->phone, messagesOf($school)))->toBe(['9812345678', '1712345']);
});

it('stores a message as possible spam when nps_office_note is filled, emails nothing, and answers as success', function (string $mode): void {
    $school = formsSchool();
    Mail::fake();

    // The honeypot is in both forms: off-screen by an inline style, out of the tab order and of autofill.
    foreach (['/admissions', '/contact'] as $path) {
        expect((string) http()->get(siteUrl($school, $mode, $path))->getContent())
            ->toContain('<div style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;" aria-hidden="true">')
            ->toContain('<input type="text" name="nps_office_note" value="" tabindex="-1" autocomplete="off">');
    }

    $ip = '198.51.100.201';
    http()->followingRedirects()->withServerVariables(['REMOTE_ADDR' => $ip])->post(siteUrl($school, $mode, '/admissions/enquiry'), enquiryFields(['nps_office_note' => 'Buy now']))
        ->assertOk()->assertSee('Thank you. Your inquiry has been noted.');

    [$message] = messagesOf($school);
    expect([$message->suspected_spam, $message->noticed, $message->name])->toBe([true, false, 'Sonam Dema'])
        ->and(deliveriesOf($school))->toBe(0);
    Mail::assertNothingSent();
})->with('site modes');

it('refuses the fourth message in a minute from one IP with 429, across the host and the /site/{slug} address', function (): void {
    $school = formsSchool();
    $ip = '203.0.113.7';

    postForm($school, 'host', '/contact', contactFields(), $ip)->assertRedirect();
    postForm($school, 'slug', '/contact', contactFields(), $ip)->assertRedirect();
    // A refused form counts as a try too.
    postForm($school, 'host', '/admissions/enquiry', enquiryFields(['name' => '']), $ip)->assertRedirect();
    postForm($school, 'slug', '/admissions/enquiry', enquiryFields(), $ip)->assertStatus(429)->assertSee(__('website.public.refused.too_many'));
    postForm($school, 'host', '/contact', contactFields(), $ip)->assertStatus(429);

    // Another address is not held back; a minute later this one may send again.
    postForm($school, 'host', '/contact', contactFields(), '203.0.113.8')->assertRedirect();
    http()->travel(61)->seconds();
    postForm($school, 'slug', '/contact', contactFields(), $ip)->assertRedirect();

    expect(messagesOf($school))->toHaveCount(4);
});

it('refuses the twenty-first message in a day from one IP', function (): void {
    $school = formsSchool();
    $ip = '203.0.113.9';

    for ($sent = 1; $sent <= 20; $sent++) {
        postForm($school, $sent % 2 === 0 ? 'host' : 'slug', '/contact', contactFields(), $ip)->assertRedirect();
        if ($sent % 3 === 0) {
            http()->travel(61)->seconds();
        }
    }

    // Hours later, the same day: still refused.
    http()->travel(5)->hours();
    postForm($school, 'host', '/contact', contactFields(), $ip)->assertStatus(429);

    // A day after the first, it may send again.
    http()->travel(1)->day();
    postForm($school, 'host', '/contact', contactFields(), $ip)->assertRedirect();
    expect(messagesOf($school))->toHaveCount(21);
});

it('refuses a body over 16 KB and a message over 2,000 characters', function (string $mode): void {
    $school = formsSchool();

    // Over 16 KB: the site's refusal page, 413, and nothing kept, whatever field carries it.
    postForm($school, $mode, '/contact', contactFields(['padding' => str_repeat('x', LimitFormBody::MAX_BYTES)]))
        ->assertStatus(413)->assertSee(__('website.public.refused.too_large'));
    postForm($school, $mode, '/admissions/enquiry', enquiryFields(['message' => ['x' => str_repeat('y', LimitFormBody::MAX_BYTES)]]))->assertStatus(413);
    // The raw body is measured too (decoded), for what PHP leaves unparsed (a pair with no name, past max_input_vars).
    http()->call('POST', siteUrl($school, $mode, '/contact'), [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'REMOTE_ADDR' => '198.51.100.250'], 'name=x&='.str_repeat('z', LimitFormBody::MAX_BYTES))
        ->assertStatus(413);

    // 2,001 characters: refused on the message in words; 2,000 are kept, in Dzongkha too (about 6 KB of UTF-8).
    postForm($school, $mode, '/contact', contactFields(['message' => str_repeat('a', 2001)]))->assertRedirect()
        ->assertSessionHasErrors(['message' => 'Keep this to 2000 characters or fewer.']);
    expect(messagesOf($school))->toBe([]);

    postForm($school, $mode, '/contact', contactFields(['message' => str_repeat('a', 2000)]))->assertSessionHasNoErrors();
    postForm($school, $mode, '/contact', contactFields(['message' => str_repeat('ཀ', 2000)]))->assertSessionHasNoErrors();
    expect(array_map(fn (WebsiteMessage $message): int => mb_strlen($message->message), messagesOf($school)))->toBe([2000, 2000]);
})->with('site modes');

it('puts a CSRF token field in both forms', function (string $mode): void {
    $school = formsSchool();

    foreach (['/admissions', '/contact'] as $path) {
        http()->get(siteUrl($school, $mode, $path))->assertOk()->assertSee('<input type="hidden" name="_token"', false);
    }
})->with('site modes');

it('answers a POST without a token with the refusal page, with CSRF checking switched on for the test', function (string $mode): void {
    $school = formsSchool();
    checkCsrf();

    postForm($school, $mode, '/contact', contactFields())->assertStatus(419)->assertSee(__('website.public.refused.expired'));
    postForm($school, $mode, '/admissions/enquiry', [...enquiryFields(), '_token' => 'not-the-token'])->assertStatus(419);
    expect(messagesOf($school))->toBe([]);

    // With the session's token, the same post goes through.
    http()->withSession(['_token' => 'the-session-token']);
    postForm($school, $mode, '/contact', [...contactFields(), '_token' => 'the-session-token'])->assertRedirect(siteUrl($school, $mode, '/contact').'#message');
    expect(messagesOf($school))->toHaveCount(1);
})->with('site modes');

it('renders the refusal page in the site design for 419, 429 and 413', function (string $mode): void {
    $school = formsSchool();
    $home = $mode === 'host' ? '/' : '/site/'.$school->slug;
    $ip = '203.0.113.20';

    // Too large (it counts as a try), two sent, then too many; then the form posted without its token.
    $refusals = [];
    $refusals[413] = postForm($school, $mode, '/contact', contactFields(['padding' => str_repeat('x', LimitFormBody::MAX_BYTES + 1)]), $ip);
    postForm($school, $mode, '/contact', contactFields(), $ip)->assertRedirect();
    postForm($school, $mode, '/contact', contactFields(), $ip)->assertRedirect();
    $refusals[429] = postForm($school, $mode, '/contact', contactFields(), $ip);
    checkCsrf();
    $refusals[419] = postForm($school, $mode, '/contact', contactFields(), '203.0.113.21');

    foreach ([419 => 'expired', 429 => 'too_many', 413 => 'too_large'] as $status => $line) {
        $refusals[$status]->assertStatus($status)
            ->assertSee(asset('website-assets/css/styles.css'), false)
            ->assertSee('<h1>'.e(__("website.public.refused.{$line}")).'</h1>', false)
            ->assertSee('<a class="btn btn--solid" href="'.$home.'">'.__('website.public.refused.home').'</a>', false);
    }
})->with('site modes');

it('stops emailing after 30 notices in an hour but keeps every message', function (): void {
    $school = formsSchool();
    Mail::fake();

    // 30 notices in the last hour (as stored), and one older one that no longer counts.
    inSchool($school, function (): void {
        http()->travel(-61)->minutes();
        WebsiteMessage::factory()->create();
        http()->travelBack();
        WebsiteMessage::factory()->count(ReceiveMessage::NOTICES_PER_HOUR - 1)->create();
        // Possible spam and messages not emailed do not count.
        WebsiteMessage::factory()->create(['noticed' => false, 'suspected_spam' => true]);
        WebsiteMessage::factory()->create(['noticed' => false]);
    });

    // The 30th notice of the hour still goes out, the 31st does not; both messages are kept.
    postForm($school, 'host', '/contact', contactFields(['name' => 'Thirtieth']))->assertSessionHasNoErrors();
    postForm($school, 'host', '/contact', contactFields(['name' => 'Thirty-first']))->assertSessionHasNoErrors();
    $sent = inSchool($school, fn (): array => WebsiteMessage::query()->whereIn('name', ['Thirtieth', 'Thirty-first'])->orderBy('id')->pluck('noticed')->all());
    expect($sent)->toBe([true, false])->and(deliveriesOf($school))->toBe(1);
    Mail::assertSent(NoticeMail::class, 1);

    // An hour on, the school is emailed again.
    http()->travel(61)->minutes();
    $later = inSchool($school, fn (): WebsiteMessage => app(ReceiveMessage::class)->handle(MessageKind::Contact, ['name' => 'Later', 'reach' => 'later@example.test', 'child_name' => null, 'grade' => null, 'message' => 'Hello']));
    expect($later->noticed)->toBeTrue();
});

it('keeps the message and sends nothing, without an error, while the site has no contact email', function (): void {
    $school = formsSchool(email: null);
    Mail::fake();

    postForm($school, 'host', '/admissions/enquiry', enquiryFields())->assertRedirect(siteUrl($school, 'host', '/admissions').'#inquiry')->assertSessionHas('website.form.sent', 'enquiry');

    [$message] = messagesOf($school);
    expect($message->noticed)->toBeFalse()->and(deliveriesOf($school))->toBe(0);
    Mail::assertNothingSent();

    // Nor with an email that is only drafted, never published.
    inSchool($school, fn () => WebsitePage::factory()->create(['key' => PageKey::Site, 'draft' => ['email' => 'office@hillview.test']]));
    postForm($school, 'host', '/contact', contactFields())->assertSessionHasNoErrors();
    expect(deliveriesOf($school))->toBe(0);
});

it('stores the message in the host\'s school only, and the other school cannot read it as sms_app', function (): void {
    $hillview = formsSchool('hillview.test', 'office@hillview.test');
    $riverside = formsSchool('riverside.test', 'office@riverside.test');
    Mail::fake();

    postForm($hillview, 'host', '/contact', contactFields(['name' => 'Only Hillview']))->assertSessionHasNoErrors();
    postForm($riverside, 'slug', '/contact', contactFields(['name' => 'Only Riverside']))->assertSessionHasNoErrors();

    [$message] = messagesOf($hillview);
    expect($message->name)->toBe('Only Hillview')->and($message->school_id)->toBe($hillview->id)
        ->and(array_map(fn (WebsiteMessage $row): string => $row->name, messagesOf($riverside)))->toBe(['Only Riverside'])
        ->and(inSchool($riverside, fn (): bool => WebsiteMessage::query()->whereKey($message->id)->exists()))->toBeFalse();
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('office@hillview.test') && str_contains($mail->text, 'Only Hillview'));
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('office@riverside.test') && str_contains($mail->text, 'Only Riverside'));
});
