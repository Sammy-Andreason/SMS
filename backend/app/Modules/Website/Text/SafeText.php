<?php

declare(strict_types=1);

namespace App\Modules\Website\Text;

use Dom\HTMLDocument;
use InvalidArgumentException;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The safe text format (website plan W3, Review Focus 3, N31): what staff type for news and page text, and the HTML
 * the public site shows of it. A few marks only: a blank line starts a paragraph, `**bold**`, `*italic*`,
 * `[words](https://...)` and a line starting `- ` for a bulleted list. Everything else typed is shown as text.
 *
 * fromSource() keeps the source (what the editor shows again) and the HTML (what the site shows). clean() is the
 * sanitizer alone, run again on every render of stored HTML (components/safe-text.blade.php), so HTML in the database
 * is never trusted as it is.
 */
final readonly class SafeText
{
    /** The longest source, in characters. */
    public const int MAX_SOURCE = 20000;

    /**
     * The longest HTML, in bytes (N31). The sanitizer cuts its input at a default of 20,000 bytes without saying so;
     * it is told this instead. fromSource refuses longer HTML, and clean() renders nothing of longer stored HTML.
     */
    public const int MAX_HTML_BYTES = 200_000;

    /**
     * The deepest nesting of the parsed text: the document, its paragraphs and lists, and the bold, italic and links
     * inside each other. CommonMark renders recursively, and a source of a few thousand nested marks (`***...a***...`,
     * well under MAX_SOURCE) overflows the stack and crashes PHP; such a source is refused before rendering.
     */
    public const int MAX_DEPTH = 32;

    /**
     * The deepest nesting of stored HTML that clean() renders. The sanitizer walks the HTML recursively, and HTML
     * nested about 10,000 levels deep (written straight into the database: fromSource never makes more than
     * MAX_DEPTH) crashes PHP; deeper HTML than this renders as nothing. Far above what fromSource makes, far below
     * the crash.
     */
    public const int MAX_STORED_DEPTH = 256;

    private function __construct(public string $source, public string $html) {}

    /**
     * The text staff typed, with its HTML.
     *
     * @throws InvalidArgumentException when the source is not valid UTF-8, is over MAX_SOURCE characters, is nested
     *                                  deeper than MAX_DEPTH, or makes HTML over MAX_HTML_BYTES
     */
    public static function fromSource(string $source): self
    {
        if (! mb_check_encoding($source, 'UTF-8')) {
            throw new InvalidArgumentException('The text is not valid UTF-8.');
        }

        if (mb_strlen($source) > self::MAX_SOURCE) {
            throw new InvalidArgumentException('The text is longer than '.self::MAX_SOURCE.' characters.');
        }

        $environment = self::converter()->getEnvironment();
        $document = (new MarkdownParser($environment))->parse(self::plainLines($source));
        self::refuseDeepNesting($document);

        $parsed = (new HtmlRenderer($environment))->renderDocument($document)->getContent();
        self::refuseLongHtml($parsed);

        $html = trim(self::clean($parsed));
        self::refuseLongHtml($html);

        return new self($source, $html);
    }

    /**
     * Stored HTML made safe: only p, strong, em, ul, li, br and links (http, https, mailto or root-relative, each
     * with rel="noopener nofollow"); other elements keep their words, or are dropped with them (script, style, ...).
     * HTML over MAX_HTML_BYTES, or nested deeper than MAX_STORED_DEPTH, gives nothing: only HTML written straight
     * into the database can be either, and the first is checked before any parsing, which is the cost.
     */
    public static function clean(string $html): string
    {
        if (strlen($html) > self::MAX_HTML_BYTES || self::nestsTooDeep($html)) {
            return '';
        }

        $clean = self::sanitizer()->sanitize($html);

        // Keep the words of a link the sanitizer left without an address (a refused scheme) or with one that is
        // neither absolute nor root-relative (`gallery`, `../x`, `#top`, `//host`): only `/gallery`, `/news/x` pass.
        // The (string) casts here and below differ from the bare call only when PCRE itself fails (null), which no
        // input of this size reaches, and the words after a link's attributes are escaped, so searching the whole
        // link for its href finds the same one: those mutants are ignored on their lines.
        return (string) preg_replace_callback( // @pest-mutate-ignore: RemoveStringCast
            '~<a\b([^>]*)>(.*?)</a>~s',
            fn (array $link): string => self::keepsLink($link[1]) ? $link[0] : $link[2], // @pest-mutate-ignore: DecrementInteger
            $clean,
        );
    }

    /**
     * Stored HTML as a public page shows it: clean(), then every root-relative link prefixed with $base (the site's
     * address, SiteUrls::base(): empty on the school's domain, `/site/{slug}` under a staff host), so `/gallery`
     * opens the gallery in both address modes.
     */
    public static function forPage(string $html, string $base): string
    {
        return (string) preg_replace_callback( // @pest-mutate-ignore: RemoveStringCast
            '~(<a\b[^>]*?\shref=")/(?![/\\\\])~',
            fn (array $link): string => $link[1].e($base).'/',
            self::clean($html),
        );
    }

    /** Whether a cleaned link's attributes carry an address it keeps: http, https, mailto or root-relative. */
    private static function keepsLink(string $attributes): bool
    {
        if (preg_match('~\shref="([^"]+)"~', $attributes, $href) !== 1) {
            return false;
        }

        // Defensive: the sanitizer decodes entities and writes back only `&#NN;` for symbols that the pattern below
        // allows anyway, so no input makes these two mutants differ.
        $address = html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'); // @pest-mutate-ignore: BitwiseOrToBitwiseAnd,UnwrapHtmlEntityDecode

        return preg_match('~^(?:https?://|mailto:|/(?![/\\\\]))[^\s\x00-\x1F\x7F\\\\]*$~i', $address) === 1;
    }

    /** Walks the parsed text without recursion (NodeWalker), keeping the nodes that hold others and are open. */
    private static function refuseDeepNesting(Document $document): void
    {
        $open = [];
        $walker = $document->walker();

        while (($event = $walker->next()) !== null) {
            $node = $event->getNode();
            // A block without children (an empty list item) cannot sit deeper than its parents allow, so skipping it
            // too changes no outcome.
            if (! $node instanceof AbstractBlock && ! $node->hasChildren()) { // @pest-mutate-ignore: InstanceOfToFalse
                continue;
            }

            // Entering and leaving swapped (this mutant) still finds exactly the texts nested deeper than MAX_DEPTH: the
            // leaves after the deepest entry count the same open nodes.
            if (! $event->isEntering()) { // @pest-mutate-ignore: IfNegated,RemoveNot
                // Only count($open) is read, so shifting the first element instead is the same.
                array_pop($open); // @pest-mutate-ignore: ArrayPopToArrayShift

                continue;
            }

            $open[] = $node;
            if (count($open) > self::MAX_DEPTH) {
                throw new InvalidArgumentException('The text is nested deeper than '.self::MAX_DEPTH.' levels.');
            }
        }
    }

    /**
     * Whether $html, parsed as the sanitizer parses it (an HTML5 document in standards mode), has elements nested more
     * than MAX_STORED_DEPTH deep inside its body. The parser itself does not recurse, and the tree is walked here
     * from a list of the elements still to visit, not by recursion. Counting the tags instead would be fooled by a
     * closing tag that closes nothing (`<div></span>`) or one inside a comment, which the parser ignores.
     */
    private static function nestsTooDeep(string $html): bool
    {
        // The document is -2 deep, so <html> is -1, <body> 0, and the stored HTML's own elements 1 and below.
        $toVisit = [[HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR, 'UTF-8'), -2]];

        // Which element is visited next changes no outcome, only the order: taking the first instead is the same.
        while (($next = array_pop($toVisit)) !== null) { // @pest-mutate-ignore: ArrayPopToArrayShift
            [$node, $depth] = $next;
            if ($depth > self::MAX_STORED_DEPTH) {
                return true;
            }

            foreach ($node->children as $child) {
                $toVisit[] = [$child, $depth + 1];
            }
        }

        return false;
    }

    private static function refuseLongHtml(string $html): void
    {
        if (strlen($html) > self::MAX_HTML_BYTES) {
            throw new InvalidArgumentException('The text makes more than '.self::MAX_HTML_BYTES.' bytes of HTML.');
        }
    }

    /**
     * The source, line by line, so text pasted from Word, Google Docs or an email makes only paragraphs and bulleted
     * lists (Review Focus 3): leading spaces and tabs go (no code blocks, no nesting); a bullet glyph (`•`, `·`,
     * `*`, `–`, `+`), a space and some words become `- `; a bullet glyph with nothing after it, or nothing visible
     * (a zero-width space), is shown as typed (an empty list item, or under a line of text a heading's underline,
     * would come of it); then the marks that would start another block are escaped, after a bullet too, so they show
     * as typed.
     */
    private static function plainLines(string $source): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));

        foreach ($lines as $index => $line) {
            $line = ltrim($line, " \t");

            if (! self::isMarksOnly($line) && preg_match('/^(?:[-*+•·–])[ \t]+(\S.*)$/u', $line, $bullet) === 1
                && preg_match('/[^\s\p{Cf}]/u', $bullet[1]) === 1) {
                $line = '- '.self::escapeBlockStart($bullet[1]);
            } else {
                $line = self::escapeBlockStart($line);
            }

            // An image (`![words](address)`) would be dropped with its words: shown as typed instead.
            $lines[$index] = str_replace('![', '!\[', $line);
        }

        return implode("\n", $lines);
    }

    /**
     * $text with a backslash before what would make it a heading (`#`, or a line of `-`, `=`, `*`, `_` under text),
     * a quote (`>`), code (backticks, `~`), a block of HTML (`<div>`, `<p>`, `<!-- -->`: CommonMark would show it as
     * text outside any paragraph and run its lines together; a typed `<https://...>` then shows as typed too), a
     * numbered list (`1.`, `2)`), a link definition (`[x]: ...`) or a bullet mark followed by a space or nothing (a
     * nested list after a bullet; a lone `+` would otherwise start an empty list).
     */
    private static function escapeBlockStart(string $text): string
    {
        if (self::isMarksOnly($text)) {
            return '\\'.$text;
        }

        // One mark at the start: `#`, `>`, `~`, `<`, the `.` or `)` after a number, the `[` of `[x]:`, a bullet mark.
        $mark = '/^(?:[#>~<]|\d+\K[.)]|\[(?=[^\]]*\]:)|[-*+](?=[ \t]|$))/';
        $text = (string) preg_replace($mark, '\\\\$0', $text); // @pest-mutate-ignore: RemoveStringCast

        // Every backtick of a leading run.
        return (string) preg_replace_callback('/^`+/', fn (array $run): string => str_repeat('\\`', strlen($run[0])), $text); // @pest-mutate-ignore: RemoveStringCast
    }

    /** A line of only `-`, `=`, `*`, `_` and spaces: a rule, or the underline of a heading. */
    private static function isMarksOnly(string $text): bool
    {
        return preg_match('/^[-=*_][-=*_ \t]*$/', $text) === 1;
    }

    private static function converter(): CommonMarkConverter
    {
        // Built on each call, not kept in a static: a kept one is built inside whichever test runs first, so the
        // mutation run would credit these lines to that one test alone.
        //
        // The CommonMark core only (no tables, no strikethrough): HTML typed is shown as text, unsafe links lose
        // their address, and a single line break stays one.
        return new CommonMarkConverter([
            'html_input' => 'escape',
            // The sanitizer drops an unsafe address again, so this setting alone changes no output.
            'allow_unsafe_links' => false, // @pest-mutate-ignore: FalseToTrue,RemoveArrayItem
            // Only blocks nest by this count and the escaped text above never makes more than three levels of them
            // (document, list, item), so no input reaches the limit: a backstop only.
            'max_nesting_level' => 10, // @pest-mutate-ignore: DecrementInteger,IncrementInteger,RemoveArrayItem
            'renderer' => ['soft_break' => "<br />\n"],
        ]);
    }

    private static function sanitizer(): HtmlSanitizer
    {
        $config = (new HtmlSanitizerConfig)
            // Its default (20,000 bytes) would cut a long article's HTML short.
            ->withMaxInputLength(self::MAX_HTML_BYTES)
            ->allowElement('p')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('ul')
            ->allowElement('li')
            ->allowElement('br')
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowRelativeLinks()
            ->forceAttribute('a', 'rel', 'noopener nofollow');

        // Kept as their words: what pasted or older HTML may carry. Every other element is dropped with its words.
        foreach (['div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'ol', 'pre', 'code', 'b', 'i', 'u',
            'section', 'article', 'font', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th'] as $element) {
            $config = $config->blockElement($element);
        }

        // The sanitizer drops an element it was not told about, with its words, so this list only says so out loud
        // (a library default that changed would not let one of them through): its mutants are ignored.
        foreach (['script', 'style', 'iframe', 'object', 'embed', 'form', 'img', 'svg', 'math'] as $element) { // @pest-mutate-ignore: ForeachEmptyIterable,RemoveArrayItem
            $config = $config->dropElement($element);
        }

        return new HtmlSanitizer($config);
    }
}
