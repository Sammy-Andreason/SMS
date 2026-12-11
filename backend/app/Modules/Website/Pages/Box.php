<?php

declare(strict_types=1);

namespace App\Modules\Website\Pages;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Text\SafeText;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * One filled-in box of a page's text (website plan W9, PageSchema), and what it takes (validated()):
 *
 *  - text(max): words over one or more lines (escaped on the site; a line break stays one);
 *  - line(max): words on one line (a line break typed becomes a space);
 *  - safe(max): the safe text format (SafeText): its source in, `{source, html}` stored; never HTML from input;
 *  - photo(altFrom): `{id, alt}`, the id a page photo of this school (owned by no album or event), the alt its
 *    description, which when left blank is the box named by altFrom beside it (the section's heading);
 *  - url(schemes): a full web address of one of $schemes, with a host, no user name, no space or control character;
 *  - internal(): a button's target, one of PageSchema::TARGETS (stored as its key, linked by the code);
 *  - place(): a map's place name (letters of any script, Dzongkha's tsheg and shad, digits, spaces and , . - ' &),
 *    built into the map's embed
 *    address by the code only (PageContent::mapEmbed), never a typed address;
 *  - email(), phone() (a Bhutanese mobile or landline, Phone::normalizeWithLandline), flag() (yes or no);
 *  - list(fields, min, max): between min and max items, each with exactly $fields.
 *
 * Every box may be left blank (an empty page is valid), but a list keeps at least min items (blank ones then).
 */
final readonly class Box
{
    public const string TEXT = 'text';

    public const string LINE = 'line';

    public const string SAFE = 'safe';

    public const string PHOTO = 'photo';

    public const string URL = 'url';

    public const string INTERNAL = 'internal';

    public const string PLACE = 'place';

    public const string EMAIL = 'email';

    public const string PHONE = 'phone';

    public const string FLAG = 'flag';

    public const string LIST = 'list';

    /** The longest web address a url box takes. */
    public const int MAX_URL = 500;

    /** The longest place name. */
    public const int MAX_PLACE = 200;

    /** The longest photo description. */
    public const int MAX_ALT = 255;

    /**
     * @param  list<string>  $schemes  a url box's
     * @param  array<string, Box>  $fields  a list's, by name
     */
    private function __construct(
        public string $kind,
        public int $max = 0,
        public array $schemes = [],
        public array $fields = [],
        public int $min = 0,
        public ?string $altFrom = null,
    ) {}

    public static function text(int $max): self
    {
        return new self(self::TEXT, $max);
    }

    public static function line(int $max): self
    {
        return new self(self::LINE, $max);
    }

    public static function safe(int $max): self
    {
        if ($max > SafeText::MAX_SOURCE) {
            throw new LogicException('A safe box holds at most '.SafeText::MAX_SOURCE.' characters.');
        }

        return new self(self::SAFE, $max);
    }

    /** @param  string|null  $altFrom  the box beside it (same section or list item) whose words are its alt when left blank */
    public static function photo(?string $altFrom = null): self
    {
        return new self(self::PHOTO, altFrom: $altFrom);
    }

    /** @param  list<string>  $schemes  lowercase: ['https'] or ['https', 'http'] */
    public static function url(array $schemes = ['https']): self
    {
        return new self(self::URL, self::MAX_URL, schemes: $schemes);
    }

    public static function internal(): self
    {
        return new self(self::INTERNAL);
    }

    public static function place(): self
    {
        return new self(self::PLACE, self::MAX_PLACE);
    }

    public static function email(): self
    {
        return new self(self::EMAIL);
    }

    public static function phone(): self
    {
        return new self(self::PHONE);
    }

    public static function flag(): self
    {
        return new self(self::FLAG);
    }

    /** @param  array<string, Box>  $fields */
    public static function list(array $fields, int $min, int $max): self
    {
        return new self(self::LIST, $max, fields: $fields, min: $min);
    }

    /** What the box stores when left blank. */
    public function blank(): mixed
    {
        return match ($this->kind) {
            self::SAFE => ['source' => '', 'html' => ''],
            self::PHOTO => ['id' => null, 'alt' => ''],
            self::FLAG => false,
            self::LIST => array_fill(0, $this->min, $this->blankItem()),
            default => '',
        };
    }

    /** @return array<string, mixed> one blank item of a list */
    public function blankItem(): array
    {
        return array_map(fn (Box $field): mixed => $field->blank(), $this->fields);
    }

    /**
     * $value as the box stores it, or a FieldError on $path. Null (the box left out) is blank.
     *
     * @throws FieldError
     */
    public function validated(mixed $value, string $path): mixed
    {
        if ($value === null) {
            return $this->blank();
        }

        return match ($this->kind) {
            self::TEXT => $this->words($value, $path, multiline: true),
            self::LINE => $this->words($value, $path, multiline: false),
            self::SAFE => $this->safeText($value, $path),
            self::PHOTO => $this->photoBox($value, $path),
            self::URL => $this->address($value, $path),
            self::INTERNAL => is_string($value) && ($value === '' || array_key_exists($value, PageSchema::TARGETS)) ? $value : throw new FieldError($path, 'website.pages.target_invalid'),
            self::PLACE => $this->placeName($value, $path),
            self::EMAIL => FieldInput::email($value, new FieldError($path, 'website.pages.email_invalid')) ?? '',
            self::PHONE => FieldInput::phoneWithLandline($value, new FieldError($path, 'website.pages.phone_invalid')) ?? '',
            self::FLAG => FieldInput::bool($value, new FieldError($path, 'website.pages.text_invalid')),
            default => $this->items($value, $path),
        };
    }

    private function words(mixed $value, string $path, bool $multiline): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new FieldError($path, 'website.pages.text_invalid');
        }

        $value = self::withoutControls(str_replace(["\r\n", "\r"], "\n", $value));
        $value = trim($multiline ? $value : (string) preg_replace('/\v+/u', ' ', $value));
        if (mb_strlen($value) > $this->max) {
            throw new FieldError($path, 'website.pages.too_long', ['max' => (string) $this->max]);
        }

        return $value;
    }

    /**
     * $value (valid UTF-8) without the control characters a keyboard never types: the tab and the line breaks stay
     * (and the vertical tab and form feed, which a line box makes a space). Postgres refuses a NUL in jsonb text, so
     * a crafted update would otherwise be a server error, not a refusal.
     */
    private static function withoutControls(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]/', '', $value);
    }

    /** @return array{source: string, html: string} */
    private function safeText(mixed $value, string $path): array
    {
        if (is_array($value)) {
            // The form binds the source; the HTML is always made here, never taken.
            $unknown = array_diff(array_map('strval', array_keys($value)), ['source']);
            if ($unknown !== []) {
                throw new FieldError($path.'.'.reset($unknown), 'website.pages.unknown_box');
            }
            $value = $value['source'] ?? '';
        }
        if (! is_string($value)) {
            throw new FieldError($path, 'website.pages.text_invalid');
        }
        if (mb_check_encoding($value, 'UTF-8')) {
            $value = self::withoutControls($value);
            if (mb_strlen($value) > $this->max) {
                throw new FieldError($path, 'website.pages.too_long', ['max' => (string) $this->max]);
            }
        }

        try {
            $text = SafeText::fromSource(trim($value));
        } catch (InvalidArgumentException) {
            throw new FieldError($path, 'website.pages.safe_invalid');
        }

        return ['source' => $text->source, 'html' => $text->html];
    }

    /** @return array{id: ?string, alt: string} */
    private function photoBox(mixed $value, string $path): array
    {
        if (! is_array($value)) {
            throw new FieldError($path, 'website.pages.photo_unknown');
        }
        $unknown = array_diff(array_map('strval', array_keys($value)), ['id', 'alt']);
        if ($unknown !== []) {
            throw new FieldError($path.'.'.reset($unknown), 'website.pages.unknown_box');
        }

        $id = $value['id'] ?? null;
        if ($id === '') {
            $id = null;
        }
        // A page photo of this school (RLS): owned by no album or event. The id's shape first, so a text never
        // reaches the uuid column.
        if ($id !== null && (! is_string($id) || ! Str::isUuid($id) || ! WebsitePhoto::query()->whereKey($id)->whereNull('album_id')->whereNull('event_id')->exists())) {
            throw new FieldError($path, 'website.pages.photo_unknown');
        }

        $alt = FieldInput::text($value['alt'] ?? null, new FieldError($path.'.alt', 'website.pages.too_long', ['max' => (string) self::MAX_ALT]), self::MAX_ALT) ?? '';

        return ['id' => $id, 'alt' => $alt];
    }

    private function address(mixed $value, string $path): string
    {
        $invalid = new FieldError($path, 'website.pages.url_invalid');
        if (! is_string($value)) {
            throw $invalid;
        }
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        // No space, control character, backslash, quote or angle bracket anywhere; then a URL the filter takes, of an
        // allowed scheme, with a host and no user name or password.
        if (mb_strlen($value) > $this->max || preg_match('/[\s\x00-\x1F\x7F\\\\"\'<>`]/u', $value) === 1 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw $invalid;
        }
        $parts = parse_url($value);
        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), $this->schemes, true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw $invalid;
        }

        return $value;
    }

    private function placeName(mixed $value, string $path): string
    {
        if (! is_string($value) || preg_match("/\A[\p{L}\p{M}\p{N}\x{0F0B}-\x{0F0E} ,.\-'&]*\z/u", $value = trim($value)) !== 1 || mb_strlen($value) > $this->max) {
            throw new FieldError($path, 'website.pages.place_invalid');
        }

        return $value;
    }

    /** @return list<array<mixed>> */
    private function items(mixed $value, string $path): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < $this->min || count($value) > $this->max) {
            throw new FieldError($path, 'website.pages.list_length', ['min' => (string) $this->min, 'max' => (string) $this->max]);
        }

        $items = [];
        foreach ($value as $index => $item) {
            $itemPath = $path.'.'.$index;
            if (! is_array($item)) {
                throw new FieldError($itemPath, 'website.pages.unknown_box');
            }
            $unknown = array_diff(array_map('strval', array_keys($item)), array_keys($this->fields));
            if ($unknown !== []) {
                throw new FieldError($itemPath.'.'.reset($unknown), 'website.pages.unknown_box');
            }

            $stored = [];
            foreach ($this->fields as $name => $field) {
                $stored[$name] = $field->validated($item[$name] ?? null, $itemPath.'.'.$name);
            }
            $items[] = PageSchema::withAltDefaults($this->fields, $stored);
        }

        return $items;
    }
}
