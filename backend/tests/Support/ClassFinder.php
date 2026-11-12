<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Maps PHP files under a root directory to the classes they declare, by PSR-4 convention.
 */
final class ClassFinder
{
    /**
     * @param  array<string, string>  $roots  backend-relative directory => namespace prefix (with trailing backslash)
     * @return list<class-string>
     */
    public static function classes(array $roots, ?string $directoryName = null): array
    {
        $classes = [];

        foreach ($roots as $directory => $namespace) {
            $base = SourceFile::root().'/'.$directory;

            if (! is_dir($base)) {
                continue;
            }

            foreach (SourceFile::in([$directory]) as $file) {
                $relative = substr($file->path, strlen($directory) + 1);

                if ($directoryName !== null && ! in_array($directoryName, explode('/', dirname($file->path)), true)) {
                    continue;
                }

                $class = $namespace.str_replace('/', '\\', substr($relative, 0, -4));

                if (class_exists($class)) {
                    $classes[] = $class;
                }
            }
        }

        sort($classes);

        return $classes;
    }
}
