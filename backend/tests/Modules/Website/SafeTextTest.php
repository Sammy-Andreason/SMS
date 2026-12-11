<?php

declare(strict_types=1);

use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\Text\SafeText;
use App\Platform\Tenancy\Http\SetPublicSchool;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Process\Process;
use Tests\Support\Website;

/*
 * The safe text format (website plan W3, Review Focus 3, N31): what staff type for news and page text, turned into
 * HTML that is safe to show on the public site, and cleaned again on every render.
 */

afterEach(function (): void {
    URL::defaults([SetPublicSchool::SLUG_PARAMETER => null, SetPublicSchool::HOST_PARAMETER => null]);
});

dataset('site modes', ['host', 'slug']);

/** Plain text as it arrives pasted from Word, Google Docs or an email: indents, tabs, numbers, glyphs, backticks. */
function pastedSample(): string
{
    return implode("\n", [
        '    Annual Sports Day',
        "\tThe whole school gathers on the field.",
        '',
        '# Wordone is not a heading',
        '> Wordtwo is not a quote',
        '```',
        'Wordthree is not code',
        '```',
        '~~~',
        'Wordfour is not code either',
        '~~~',
        '1. Wordfive is not numbered',
        '2) Wordsix is not numbered',
        '',
        '• Wordseven in a bullet',
        '· Wordeight in a bullet',
        '* Wordnine in a bullet',
        '– Wordten in a bullet',
        '- # Wordeleven inside a bullet',
        '- > Wordtwelve inside a bullet',
        '• 1. Wordthirteen inside a bullet',
        '- ```Wordfourteen inside a bullet',
        '- - Wordfifteen inside a bullet',
        '',
        'Wordsixteen above a line',
        '---',
        'Wordseventeen above equals',
        '===',
        '***',
        '___',
        '[Wordeighteen]: http://example.test/ref',
        'Look ![Wordnineteen](/x.png) here',
        '        Wordtwenty indented far',
    ]);
}

/** @return list<string> */
function pastedWords(): array
{
    return ['Annual', 'Sports', 'field', 'Wordone', 'Wordtwo', 'Wordthree', 'Wordfour', 'Wordfive', 'Wordsix', 'Wordseven',
        'Wordeight', 'Wordnine', 'Wordten', 'Wordeleven', 'Wordtwelve', 'Wordthirteen', 'Wordfourteen', 'Wordfifteen',
        'Wordsixteen', 'Wordseventeen', 'Wordeighteen', 'Wordnineteen', 'Wordtwenty'];
}

/**
 * The element names of $html's top level and of every element's children, as `parent>child` pairs.
 *
 * @return list<string>
 */
function elementPairs(string $html): array
{
    $document = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
    $pairs = [];
    $walk = function (Element $parent) use (&$walk, &$pairs): void {
        foreach ($parent->children as $child) {
            $pairs[] = strtolower($parent->tagName).'>'.strtolower($child->tagName);
            $walk($child);
        }
    };
    $walk($document->body ?? throw new LogicException('No body.'));

    return $pairs;
}

/** The text of $html as a reader sees it. */
function visibleText(string $html): string
{
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

it('keeps paragraphs, bold, italic, links and bulleted lists', function (): void {
    $text = SafeText::fromSource("First **bold** and *italic*.\n\nSee [our site](https://example.test/a).\n\n- one\n- two");

    expect($text->source)->toBe("First **bold** and *italic*.\n\nSee [our site](https://example.test/a).\n\n- one\n- two")
        ->and($text->html)->toContain('<p>First <strong>bold</strong> and <em>italic</em>.</p>')
        ->and($text->html)->toContain('<a href="https://example.test/a" rel="noopener nofollow">our site</a>')
        ->and($text->html)->toContain('<ul>')
        ->and($text->html)->toContain('<li>one</li>')
        ->and($text->html)->toContain('<li>two</li>')
        // A render never changes what was stored.
        ->and(SafeText::clean($text->html))->toBe($text->html);
});

it('shows typed HTML as text, never as markup', function (): void {
    $text = SafeText::fromSource('<script>alert(1)</script> and <b onclick="x">bold</b> and <a href="/x">x</a>');

    expect($text->html)->not->toContain('<script')
        ->and($text->html)->not->toContain('<b')
        ->and($text->html)->not->toContain('<a')
        ->and($text->html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and(visibleText($text->html))->toContain('<script>alert(1)</script>');
});

it('removes javascript:, data: and vbscript: links but keeps their words', function (): void {
    $text = SafeText::fromSource('[one](javascript:alert(1)) [two](data:text/html;base64,PHNjcmlwdD4=) [three](vbscript:x) [four](JaVaScRiPt:x)');

    expect($text->html)->not->toContain('<a')
        ->and($text->html)->not->toContain('href')
        ->and(visibleText($text->html))->toContain('one')
        ->and(visibleText($text->html))->toContain('two')
        ->and(visibleText($text->html))->toContain('three')
        ->and(visibleText($text->html))->toContain('four');

    // The same links in stored HTML, cleaned on render, and other hostile addresses: every link left is
    // https, http, mailto or root-relative; the words stay.
    $hostile = ['javascript:alert(1)', 'JaVaScRiPt:x', 'java&#9;script:x', ' javascript:x', 'data:text/html,x', 'vbscript:x',
        '//evil.test', '///evil.test', ' //evil.test', '/\evil.test', '/&#9;/evil.test', 'https:evil.test', '#top', '?q=1', '',
        'gallery', '../x', 'ftp://example.test/x'];
    foreach ($hostile as $index => $href) {
        $clean = SafeText::clean("<p><a href=\"{$href}\">word{$index}</a></p>");

        expect($clean)->toBe("<p>word{$index}</p>", $href);
    }
});

it('strips every on* attribute and style from stored HTML on clean()', function (): void {
    expect(SafeText::clean('<p onclick="x" style="color:red" class="c" id="i">Hello</p>'))->toBe('<p>Hello</p>')
        ->and(SafeText::clean('<a href="https://example.test" onmouseover="x" style="x" target="_blank" title="t">Go</a>'))
        ->toBe('<a href="https://example.test" rel="noopener nofollow">Go</a>')
        ->and(SafeText::clean('<strong onload="x">B</strong><em onfocus="x">I</em><ul onclick="x"><li onclick="x">L</li></ul><br onclick="x" />'))
        ->toBe('<strong>B</strong><em>I</em><ul><li>L</li></ul><br />');
});

it('drops script, style, iframe, img and svg with their contents', function (): void {
    $clean = SafeText::clean('<p>Keep</p><script>Bad1</script><style>Bad2</style><iframe src="https://x.test">Bad3</iframe>'
        .'<img src="x" alt="Bad4"><svg><text>Bad5</text></svg><object>Bad6</object><embed src="x"><form>Bad7</form>'
        .'<math><mi>Bad8</mi></math><p>Too</p>');

    expect($clean)->toBe('<p>Keep</p><p>Too</p>');
});

it('keeps every word of plain text pasted with indents, tabs, numbered lines, bullet glyphs and backticks', function (): void {
    $html = SafeText::fromSource(pastedSample())->html;
    $text = visibleText($html);

    foreach (pastedWords() as $word) {
        expect($text)->toContain($word);
    }

    // Nothing of the paste's own marks turned into markup, and its numbers, quotes and fences are shown as typed.
    expect($text)->toContain('1. Wordfive')
        ->and($text)->toContain('2) Wordsix')
        ->and($text)->toContain('# Wordone')
        ->and($text)->toContain('> Wordtwo')
        ->and($text)->toContain('```')
        ->and($text)->toContain('1. Wordthirteen')
        ->and($text)->toContain('Look ![Wordnineteen](/x.png) here')
        ->and($text)->toContain('[Wordeighteen]: http://example.test/ref')
        ->and(SafeText::clean($html))->toBe($html);
});

it('makes only p and ul at the top level, and li only inside ul, from pasted text', function (): void {
    $html = SafeText::fromSource(pastedSample())->html;
    $pairs = array_values(array_unique(elementPairs($html)));

    $top = array_values(array_unique(array_map(fn (string $pair): string => substr($pair, strlen('body>')), array_filter($pairs, fn (string $pair): bool => str_starts_with($pair, 'body>')))));
    sort($top);
    $allowed = ['body>p', 'body>ul', 'ul>li', 'p>br', 'li>br', 'p>strong', 'p>em', 'li>strong', 'li>em', 'strong>em', 'em>strong'];

    expect($top)->toBe(['p', 'ul'])
        ->and(array_diff($pairs, $allowed))->toBe([])
        // No text outside a paragraph or a list item at the top level.
        ->and(trim((string) preg_replace('~<(p|ul)>.*?</\1>~s', '', $html)))->toBe('')
        // Nine items: the four glyph bullets and the five bullets with marks after them, one list.
        ->and(substr_count($html, '<li>'))->toBe(9)
        ->and(substr_count($html, '<ul>'))->toBe(1);
});

it('makes no empty list item and keeps the paragraph above for a bullet mark with nothing after it', function (string $source, string $expected): void {
    $html = SafeText::fromSource($source)->html;

    expect($html)->toBe($expected)
        ->and($html)->not->toContain('<li></li>')
        // No text outside a paragraph or a list item at the top level.
        ->and(trim((string) preg_replace('~<(p|ul)>.*?</\1>~s', '', $html)))->toBe('')
        ->and(array_diff(array_unique(elementPairs($html)), ['body>p', 'body>ul', 'ul>li', 'p>br', 'li>br']))->toBe([]);
})->with([
    'plus and a space' => ['+ ', '<p>&#43;</p>'],
    'plus and a tab' => ["+\t", '<p>&#43;</p>'],
    'a bullet glyph and a space' => ['• ', '<p>•</p>'],
    'a glyph under a line of text' => ["Bring:\n• \n• Water", "<p>Bring:<br />\n•</p>\n<ul>\n<li>Water</li>\n</ul>"],
    'a middle dot between lines' => ["Line one\nLine two\n· \nLine three", "<p>Line one<br />\nLine two<br />\n·<br />\nLine three</p>"],
    'an en dash between bullets' => ["- a\n– \n- b", "<ul>\n<li>a<br />\n–</li>\n<li>b</li>\n</ul>"],
    'plus under a line of text' => ["Above\n+ ", "<p>Above<br />\n&#43;</p>"],
    // Invisible characters are nothing after a bullet mark too: a zero-width space, a byte-order mark.
    'a dash and a zero-width space' => ["- \u{200B}", "<p>- \u{200B}</p>"],
    'a bullet glyph and a byte-order mark' => ["Above\n• \u{FEFF}\u{200B}", "<p>Above<br />\n• \u{FEFF}\u{200B}</p>"],
]);

it('keeps a bullet whose words follow a zero-width space', function (): void {
    expect(SafeText::fromSource("- \u{200B}Water")->html)->toBe("<ul>\n<li>\u{200B}Water</li>\n</ul>");
});

it('keeps a single line break inside a paragraph as br', function (): void {
    $html = SafeText::fromSource("Hillview Lane\nUpper Town\n  Thimphu")->html;

    expect($html)->toBe("<p>Hillview Lane<br />\nUpper Town<br />\nThimphu</p>");
});

it('keeps the words of headings, numbered lists and pasted spans and divs in stored HTML on clean()', function (): void {
    $clean = SafeText::clean('<h1>Head1</h1><h2>Head2</h2><h6>Head6</h6><ol><li>Num1</li></ol><div><span style="x">Span1</span></div>'
        .'<blockquote>Quote1</blockquote><pre><code>Code1</code></pre><b>B1</b><i>I1</i><u>U1</u><section>Sec1</section>'
        .'<article>Art1</article><font color="red">Font1</font><table><tr><td>Td1</td><th>Th1</th></tr></table><hr>');

    foreach (['Head1', 'Head2', 'Head6', 'Num1', 'Span1', 'Quote1', 'Code1', 'B1', 'I1', 'U1', 'Sec1', 'Art1', 'Font1', 'Td1', 'Th1'] as $word) {
        expect($clean)->toContain($word);
    }

    expect(elementPairs($clean))->each->toBe('body>li')
        ->and($clean)->not->toContain('<h1')
        ->and($clean)->not->toContain('<ol')
        ->and($clean)->not->toContain('<table')
        ->and($clean)->not->toContain('<hr');
});

it('refuses a source longer than 20,000 characters', function (): void {
    expect(SafeText::MAX_SOURCE)->toBe(20000)
        ->and(SafeText::MAX_HTML_BYTES)->toBe(200_000);

    // 20,000 characters (multi-byte ones) pass; one more is refused.
    $longest = str_repeat('ཀ', SafeText::MAX_SOURCE);
    expect(SafeText::fromSource($longest)->source)->toBe($longest);

    expect(fn () => SafeText::fromSource($longest.'a'))->toThrow(InvalidArgumentException::class);
});

it('keeps the last word of a 20,000 character source made of quotes, line breaks and Dzongkha', function (): void {
    $unit = "\"ཀ\"\n";
    $source = substr(str_repeat($unit, intdiv(SafeText::MAX_SOURCE, mb_strlen($unit))), 0, -1);
    $source = mb_substr($source, 0, SafeText::MAX_SOURCE - mb_strlen('LASTWORD')).'LASTWORD';
    expect(mb_strlen($source))->toBe(SafeText::MAX_SOURCE);

    $html = SafeText::fromSource($source)->html;

    // Longer than the sanitizer's own default cut (20,000 bytes), and kept whole, on save and again on render.
    expect(strlen($html))->toBeGreaterThan(80_000)
        ->and($html)->toEndWith('LASTWORD</p>')
        ->and(SafeText::clean($html))->toBe($html);

    // Stored HTML at the limit is kept whole; HTML longer than any source can make is refused, never cut short.
    $atLimit = '<p>'.str_repeat('a', SafeText::MAX_HTML_BYTES - strlen('<p>LAST</p>')).'LAST</p>';
    expect(SafeText::clean($atLimit))->toBe($atLimit);
});

it('refuses a source whose HTML would pass 200,000 bytes rather than cut it', function (): void {
    // A web address typed in angle brackets is shown twice (as the address and as its words), and each Dzongkha
    // letter in it is nine bytes once percent-encoded: under 20,000 characters, over 200,000 bytes of HTML. (Not at
    // the start of a line, where a `<` is shown as typed.)
    $source = 'See <https://example.test/'.str_repeat('ཀ', SafeText::MAX_SOURCE - 30).'>';
    expect(mb_strlen($source))->toBeLessThanOrEqual(SafeText::MAX_SOURCE);

    expect(fn () => SafeText::fromSource($source))->toThrow(InvalidArgumentException::class);
});

it('refuses a source nested deeper than 32 levels, in a separate process so a crash fails the test', function (string $mark): void {
    // 19,999 characters: CommonMark makes about 5,000 nested emphasis tags of it, whose rendering overflows the
    // stack (a segfault, review Important 1). It is refused before rendering.
    $source = str_repeat($mark, 9999).'a'.str_repeat($mark, 9999);
    $script = 'require $argv[1]; try { App\Modules\Website\Text\SafeText::fromSource((string) stream_get_contents(STDIN)); echo "kept"; }'
        .' catch (InvalidArgumentException) { echo "refused"; }';

    $process = new Process([PHP_BINARY, '-r', $script, base_path('vendor/autoload.php')]);
    $process->setInput($source)->setTimeout(60)->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe('refused');
})->with(['stars' => '*', 'underscores' => '_']);

it('keeps text nested 32 levels deep and refuses one level more', function (): void {
    // The document, its paragraph and 30 bold tags inside each other: 32 levels.
    $deepest = str_repeat('*', 60).'a'.str_repeat('*', 60);
    $html = SafeText::fromSource($deepest)->html;
    expect(substr_count($html, '<em>') + substr_count($html, '<strong>'))->toBe(30);

    expect(fn () => SafeText::fromSource('**'.$deepest.'**'))->toThrow(InvalidArgumentException::class);

    // Ordinary nesting renders: bold and italic in a link in a list item, and bold italic.
    expect(SafeText::fromSource("- **See [the *new* hall](/hall)**\n- ***both***")->html)
        ->toBe("<ul>\n<li><strong>See <a href=\"/hall\" rel=\"noopener nofollow\">the <em>new</em> hall</a></strong></li>\n<li><em><strong>both</strong></em></li>\n</ul>");
});

it('refuses a source that is not valid UTF-8 as it refuses a too long one', function (): void {
    expect(fn () => SafeText::fromSource("Hello \xC3\x28 world"))->toThrow(InvalidArgumentException::class);
});

it('forces rel="noopener nofollow" on every link and keeps root-relative and mailto links', function (): void {
    $html = SafeText::fromSource('[a](https://example.test) [b](http://example.test) [c](mailto:office@example.test) [d](/gallery) [e](/news/x)')->html;

    expect(substr_count($html, 'rel="noopener nofollow"'))->toBe(5)
        ->and(substr_count($html, '<a '))->toBe(5)
        ->and($html)->toContain('href="mailto:office&#64;example.test"')
        ->and($html)->toContain('<a href="/gallery" rel="noopener nofollow">d</a>')
        ->and($html)->toContain('<a href="/news/x" rel="noopener nofollow">e</a>')
        // A rel typed into stored HTML is replaced, never added to.
        ->and(SafeText::clean('<a href="/x" rel="opener">x</a>'))->toBe('<a href="/x" rel="noopener nofollow">x</a>');
});

it('drops the link but keeps the words of a relative link that is not root-relative, and of //host', function (): void {
    expect(SafeText::fromSource('[gallery](gallery)')->html)->toBe('<p>gallery</p>')
        ->and(SafeText::fromSource('[up](../x)')->html)->toBe('<p>up</p>')
        ->and(SafeText::fromSource('[away](//evil.test/x)')->html)->toBe('<p>away</p>')
        ->and(SafeText::fromSource('[top](#top)')->html)->toBe('<p>top</p>')
        ->and(SafeText::fromSource('Before [**bold** words](gallery) after')->html)->toBe('<p>Before <strong>bold</strong> words after</p>');
});

it('opens the gallery from an article link to /gallery in both address modes', function (string $mode): void {
    $school = Website::school('hillview.test');
    $stored = SafeText::fromSource('See [the gallery](/gallery) and [our partner](https://example.test/gallery). Typed: href="/x"')->html;

    // What SetPublicSchool sets on a public request of this mode.
    URL::defaults($mode === 'host'
        ? [SetPublicSchool::HOST_PARAMETER => 'hillview.test']
        : [SetPublicSchool::SLUG_PARAMETER => $school->slug]);
    $urls = new SiteUrls(new SiteContext($school, $mode === 'host' ? SiteContext::HOST : SiteContext::SLUG, false));

    $rendered = Blade::render('<x-site::safe-text :html="$html" :urls="$urls" />', ['html' => $stored, 'urls' => $urls]);

    $gallery = siteUrl($school, $mode, '/gallery');
    $path = (string) parse_url($gallery, PHP_URL_PATH);
    expect($rendered)->toContain('<a href="'.$path.'" rel="noopener nofollow">the gallery</a>')
        ->and($rendered)->toContain('<a href="https://example.test/gallery" rel="noopener nofollow">our partner</a>')
        // Text that looks like a link is shown as typed, never prefixed.
        ->and($rendered)->toContain('href&#61;&#34;/x&#34;');

    // The link, made absolute against the page's own address, is the school's gallery in that mode, and is
    // answered by that school's site.
    $page = siteUrl($school, $mode, '/');
    $absolute = (string) preg_replace('~^(https?://[^/]+).*$~', '$1', $page).$path;
    expect($absolute)->toBe($gallery);

    $route = Route::getRoutes()->match(Request::create($absolute));
    expect((string) $route->getName())->toStartWith("site.{$mode}.");
})->with('site modes');

it('leaves no {!! !!} in the Website views but the safe-text component', function (): void {
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app/Modules/Website/Resources/views'), FilesystemIterator::SKIP_DOTS));
    $raw = [];
    /** @var SplFileInfo $view */
    foreach ($views as $view) {
        $source = (string) file_get_contents($view->getPathname());
        if (str_contains($source, '{!!') || str_contains($source, '@php echo') || str_contains($source, '<?php') || str_contains($source, '<?=')) {
            $raw[] = substr($view->getPathname(), strlen(base_path()) + 1);
        }
    }

    expect($raw)->toBe(['app/Modules/Website/Resources/views/components/safe-text.blade.php']);
});

it('shows a pasted line that is an HTML tag as typed, inside its paragraph, with the line breaks kept', function (): void {
    // CommonMark starts an HTML block at a line such as `<div ...>`, `<p>` or `<!-- -->`, outside any paragraph
    // (phase W1 end, W3-m2): the `<` is escaped first, so the words stay one paragraph with their line breaks.
    expect(SafeText::fromSource("<div onclick=x>\nhi\n</div>")->html)->toBe("<p>&lt;div onclick&#61;x&gt;<br />\nhi<br />\n&lt;/div&gt;</p>")
        ->and(SafeText::fromSource("<!-- note -->\nRoad 4, Thimphu")->html)->toBe("<p>&lt;!-- note --&gt;<br />\nRoad 4, Thimphu</p>")
        ->and(SafeText::fromSource("- <p>item\n- two")->html)->toBe("<ul>\n<li>&lt;p&gt;item</li>\n<li>two</li>\n</ul>")
        // A typed autolink at the start of a line is shown as typed too.
        ->and(SafeText::fromSource('<https://example.test>')->html)->toBe('<p>&lt;https://example.test&gt;</p>');
});

it('makes no HtmlString and no Htmlable anywhere in the Website module', function (): void {
    // Blade does not escape an Htmlable in {{ }}: stored HTML reaches a page only through SafeText::forPage in the
    // safe-text component (W3-m4).
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app/Modules/Website'), FilesystemIterator::SKIP_DOTS));
    $found = [];
    /** @var SplFileInfo $file */
    foreach ($files as $file) {
        $source = (string) file_get_contents($file->getPathname());
        if (preg_match('/\b(?:HtmlString|Htmlable|toHtml)\b/', $source) === 1) {
            $found[] = substr($file->getPathname(), strlen(base_path()) + 1);
        }
    }

    expect($found)->toBe([]);
});

/*
 * Phase W1 end: tests added to kill the mutants that the mutation run left in App\Modules\Website\Text.
 */

it('says in words why a source is refused', function (): void {
    expect(fn () => SafeText::fromSource(str_repeat('a', SafeText::MAX_SOURCE + 1)))
        ->toThrow(InvalidArgumentException::class, 'The text is longer than 20000 characters.')
        ->and(fn () => SafeText::fromSource('**'.str_repeat('*', 60).'a'.str_repeat('*', 60).'**'))
        ->toThrow(InvalidArgumentException::class, 'The text is nested deeper than 32 levels.')
        ->and(fn () => SafeText::fromSource('See <https://example.test/'.str_repeat('ཀ', SafeText::MAX_SOURCE - 30).'>'))
        ->toThrow(InvalidArgumentException::class, 'The text makes more than 200000 bytes of HTML.');
});

it('refuses HTML of 200,001 bytes and keeps HTML of exactly 200,000, counting what the sanitizer adds', function (): void {
    // A long address in angle brackets makes about twelve bytes of HTML for each Dzongkha letter; plain letters in a
    // paragraph after it make one byte each, so the length can be walked up to the limit one byte at a time.
    $link = 'See <https://example.test/'.str_repeat('ཀ', 16500).'>';
    $make = fn (int $letters): string => $link."\n\n".str_repeat('a', $letters);
    $fits = function (int $letters) use ($make): bool {
        try {
            SafeText::fromSource($make($letters));

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    };

    expect($fits(0))->toBeTrue()
        ->and($fits(3000))->toBeFalse();

    [$low, $high] = [0, 3000];
    while ($high - $low > 1) {
        $middle = intdiv($low + $high, 2);
        [$low, $high] = $fits($middle) ? [$middle, $high] : [$low, $middle];
    }

    // The sanitizer adds ` rel="noopener nofollow"` to the link, so the stored HTML is longer than what CommonMark
    // made; the limit is on the stored HTML.
    expect(strlen(SafeText::fromSource($make($low))->html))->toBe(SafeText::MAX_HTML_BYTES)
        ->and($fits($high))->toBeFalse();
});

it('refuses HTML over 200,000 bytes before the sanitizer can cut it short', function (): void {
    // Twelve bytes of HTML for each of 19,000 emoji in an address: the sanitizer would cut the input inside the
    // address, and what is left of it must never be stored as if it were the whole text.
    $source = 'See <https://example.test/'.str_repeat('😀', 19000).'>';
    expect(mb_strlen($source))->toBeLessThanOrEqual(SafeText::MAX_SOURCE);

    expect(fn () => SafeText::fromSource($source))->toThrow(InvalidArgumentException::class, 'bytes of HTML');
});

it('reads a Windows line end and a lone carriage return as one line break', function (): void {
    expect(SafeText::fromSource("line one\r\nline two")->html)->toBe("<p>line one<br />\nline two</p>")
        ->and(SafeText::fromSource("line one\rline two")->html)->toBe("<p>line one<br />\nline two</p>");

    // Each line after a lone carriage return is made safe too.
    $html = SafeText::fromSource("x\r# Wordx\r> Wordy")->html;
    expect($html)->not->toContain('<h1')
        ->and($html)->not->toContain('<blockquote')
        ->and($html)->toBe("<p>x<br />\n# Wordx<br />\n&gt; Wordy</p>");
});

it('shows a line of only marks, and a lone plus, as typed', function (): void {
    expect(SafeText::fromSource("Above\n---\nBelow")->html)->toBe("<p>Above<br />\n---<br />\nBelow</p>")
        // At the end of a paragraph a backslash would show, so the rule's words must come after it.
        ->and(SafeText::fromSource("Above\n---")->html)->toBe("<p>Above<br />\n---</p>")
        ->and(SafeText::fromSource("a\n===\nb")->html)->toBe("<p>a<br />\n&#61;&#61;&#61;<br />\nb</p>")
        ->and(SafeText::fromSource('+')->html)->toBe('<p>&#43;</p>')
        ->and(SafeText::fromSource("- one\n- two")->html)->toBe("<ul>\n<li>one</li>\n<li>two</li>\n</ul>");
});

it('counts the depth of one block at a time: many blocks pass, and a deep one after a plain one is refused', function (): void {
    // 60 paragraphs and 60 list items, each with bold: far more than 32 nodes in all, never 32 levels at once.
    $many = implode("\n\n", array_fill(0, 60, 'A **bold** word'))."\n\n".implode("\n", array_fill(0, 60, '- *item*'));
    expect(SafeText::fromSource($many)->html)->toContain('<strong>bold</strong>');

    $deepest = str_repeat('*', 60).'a'.str_repeat('*', 60);
    expect(fn () => SafeText::fromSource("Plain words first.\n\n**".$deepest.'**'))
        ->toThrow(InvalidArgumentException::class, 'nested deeper')
        ->and(fn () => SafeText::fromSource("Plain words first.\n\n- one\n\nMore plain words.\n\n**".$deepest.'**'))
        ->toThrow(InvalidArgumentException::class, 'nested deeper');
});

it('keeps the words of every element the safe text lets through as words', function (string $element): void {
    $clean = SafeText::clean("<{$element}>Words</{$element}>");

    expect($clean)->toContain('Words')
        ->and($clean)->not->toContain("<{$element}");
})->with(['div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ol', 'pre', 'code', 'b', 'i', 'u', 'section', 'article', 'font']);

it('keeps the words of every table element', function (): void {
    $clean = SafeText::clean('<table><thead><tr><th>HeadWord</th></tr></thead><tbody><tr><td>BodyWord</td></tr></tbody>'
        .'<tfoot><tr><td>FootWord</td></tr></tfoot></table>');

    expect($clean)->toContain('HeadWord')->toContain('BodyWord')->toContain('FootWord')
        ->and($clean)->not->toContain('<t');
});

it('drops script, style, iframe, object, form, svg and math with their words', function (string $element): void {
    expect(SafeText::clean("<p>Before</p><{$element}>Hidden</{$element}><p>After</p>"))->toBe('<p>Before</p><p>After</p>');
})->with(['script', 'style', 'iframe', 'object', 'form', 'svg', 'math']);

it('keeps https, http and mailto links and nothing else', function (): void {
    expect(SafeText::clean('<a href="https://example.test/a">One</a>'))->toBe('<a href="https://example.test/a" rel="noopener nofollow">One</a>')
        ->and(SafeText::clean('<a href="http://example.test/a">Two</a>'))->toBe('<a href="http://example.test/a" rel="noopener nofollow">Two</a>')
        ->and(SafeText::clean('<a href="mailto:a@example.test">Three</a>'))->toBe('<a href="mailto:a&#64;example.test" rel="noopener nofollow">Three</a>')
        ->and(SafeText::clean('<a href="ftp://example.test/a">Four</a>'))->toBe('Four')
        ->and(SafeText::clean('<a href="https://example.test" title="t" target="_blank" class="c">Five</a>'))
        ->toBe('<a href="https://example.test" rel="noopener nofollow">Five</a>');
});

/*
 * Phase W1 fix wave (review M4): stored HTML nested too deep for the sanitizer, which walks it recursively.
 */

it('renders nothing of stored HTML nested 10,000 levels deep, in a separate process so a crash fails the test', function (string $html): void {
    $script = 'require $argv[1]; echo "[".App\Modules\Website\Text\SafeText::clean((string) stream_get_contents(STDIN))."]";';

    $process = new Process([PHP_BINARY, '-r', $script, base_path('vendor/autoload.php')]);
    $process->setInput($html)->setTimeout(60)->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe('[]');
})->with([
    'plain' => str_repeat('<div>', 10000).'x',
    // A closing tag that closes nothing, or one in a comment, is ignored by the parser: the nesting goes on.
    'stray closing tags' => str_repeat('<div></span>', 10000).'x',
    'closing tags in comments' => str_repeat('<div><!--</div>-->', 8000).'x',
]);

it('renders stored HTML of exactly 200,000 bytes and nothing of one byte more, rather than a cut part of it', function (): void {
    // Written straight into the database: the editor never stores more (fromSource refuses it). The sanitizer would
    // cut the HTML at the limit without saying so; the page shows nothing instead, and parses nothing of it.
    $html = fn (int $bytes): string => '<p>'.str_repeat('a', $bytes - 7).'</p>';
    expect(strlen($html(SafeText::MAX_HTML_BYTES)))->toBe(SafeText::MAX_HTML_BYTES)
        ->and(SafeText::clean($html(SafeText::MAX_HTML_BYTES)))->toBe($html(SafeText::MAX_HTML_BYTES))
        ->and(SafeText::clean($html(SafeText::MAX_HTML_BYTES + 1)))->toBe('')
        ->and(SafeText::forPage($html(SafeText::MAX_HTML_BYTES + 1), '/site/x'))->toBe('')
        // Bytes, not characters: 66,667 Dzongkha letters are 200,001 bytes.
        ->and(SafeText::clean(str_repeat('ཀ', 66667)))->toBe('')
        ->and(SafeText::clean(str_repeat('ཀ', 66666)))->toBe(str_repeat('ཀ', 66666));
});

it('keeps stored HTML nested 256 levels deep and renders nothing of one level more', function (): void {
    expect(SafeText::MAX_STORED_DEPTH)->toBe(256)
        ->and(SafeText::clean(str_repeat('<div>', 256).'Kept'))->toBe('Kept')
        ->and(SafeText::clean(str_repeat('<DIV>', 257).'Kept'))->toBe('')
        ->and(SafeText::forPage(str_repeat('<span>', 257).'Kept', '/site/x'))->toBe('')
        // `<div/>` opens a div in HTML, so it counts as one.
        ->and(SafeText::clean(str_repeat('<div/>', 257).'Kept'))->toBe('');
});

it('counts only open elements: closed ones, and closing tags before any opening, do not add up', function (): void {
    expect(SafeText::clean(str_repeat('<p>Kept</p>', 300)))->toBe(str_repeat('<p>Kept</p>', 300))
        ->and(SafeText::clean(str_repeat('</div>', 300).str_repeat('<div>', 256).'Kept'))->toBe('Kept')
        ->and(SafeText::clean(str_repeat('</div>', 300).str_repeat('<div>', 257).'Kept'))->toBe('')
        // Two opened and one closed, again and again: one level deeper each time, the last time 256 and 257 deep.
        ->and(SafeText::clean(str_repeat('<div><div></div>', 255).'Kept'))->toBe('Kept')
        ->and(SafeText::clean(str_repeat('<div><div></div>', 256).'Kept'))->toBe('')
        // A closing tag that closes nothing does not take a level back.
        ->and(SafeText::clean(str_repeat('<div></span>', 256).'Kept'))->toBe('Kept')
        ->and(SafeText::clean(str_repeat('<div></span>', 257).'Kept'))->toBe('')
        // Side by side, many deep branches pass: the depth is counted back up each time.
        ->and(SafeText::clean(str_repeat(str_repeat('<div>', 200).'Kept'.str_repeat('</div>', 200), 3)))->toBe('KeptKeptKept')
        // A deep branch after shallow ones is found.
        ->and(SafeText::clean('<p>a</p><div><p>b</p></div>'.str_repeat('<div>', 257).'Kept'))->toBe('');
});

it('counts the depth as the sanitizer parses it, in standards mode, where a table closes the paragraph it starts in', function (): void {
    // Each `<p><table><td>` nests four levels (table, tbody, tr, td): 240 for 60 of them. A parse in quirks mode (no
    // doctype first) would keep each table inside its paragraph, five levels each: 300.
    $html = SafeText::clean(str_repeat('<p><table><td>', 60).'Kept');

    expect($html)->toContain('Kept')
        ->and(SafeText::clean(str_repeat('<p><table><td>', 65).'Kept'))->toBe('');
});

it('does not count an element that has no closing tag', function (string $element): void {
    $tags = str_repeat("<{$element}>", 300).str_repeat('<'.strtoupper($element).'>', 300);

    expect(SafeText::clean("<p>{$tags}Kept</p>"))->toContain('Kept');
})->with(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
