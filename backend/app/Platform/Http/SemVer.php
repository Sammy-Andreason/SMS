<?php

declare(strict_types=1);

namespace App\Platform\Http;

/** A Semantic Versioning 2.0.0 version, compared by precedence (build metadata ignored). */
final readonly class SemVer
{
    /** The official semver.org pattern. */
    private const string PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
        .'(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?'
        .'(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/D';

    /**
     * @param  list<string>  $prerelease
     */
    private function __construct(
        public int $major,
        public int $minor,
        public int $patch,
        public array $prerelease,
    ) {}

    public static function parse(string $version): ?self
    {
        if (strlen($version) > 64 || preg_match(self::PATTERN, $version, $m) !== 1) {
            return null;
        }

        $pre = $m[4] ?? '';

        return new self((int) $m[1], (int) $m[2], (int) $m[3], $pre === '' ? [] : explode('.', $pre));
    }

    /** Negative, zero or positive as this is lower than, equal to or higher than $other. */
    public function compare(self $other): int
    {
        $core = [$this->major, $this->minor, $this->patch] <=> [$other->major, $other->minor, $other->patch];

        if ($core !== 0) {
            return $core;
        }

        // A pre-release is lower than the release itself.
        if ($this->prerelease === [] || $other->prerelease === []) {
            return ($this->prerelease === []) <=> ($other->prerelease === []);
        }

        foreach ($this->prerelease as $i => $mine) {
            if (! isset($other->prerelease[$i])) {
                return 1;
            }

            $theirs = $other->prerelease[$i];
            $result = match (true) {
                ctype_digit($mine) && ctype_digit($theirs) => (int) $mine <=> (int) $theirs,
                ctype_digit($mine) => -1,
                ctype_digit($theirs) => 1,
                default => strcmp($mine, $theirs) <=> 0,
            };

            if ($result !== 0) {
                return $result;
            }
        }

        return count($this->prerelease) <=> count($other->prerelease);
    }
}
