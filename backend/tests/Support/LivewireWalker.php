<?php

declare(strict_types=1);

namespace Tests\Support;

use Livewire\Component;
use ReflectionClass;

/**
 * Discovers Livewire components: any concrete Component under a `Livewire` directory.
 */
final class LivewireWalker
{
    /** @var array<string, string> */
    public const array APP = ['app' => 'App\\'];

    /** @var array<string, string> */
    public const array FIXTURES = ['tests/Fixtures/Livewire' => 'Tests\\Fixtures\\Livewire\\'];

    /**
     * @param  array<string, string>  $roots
     * @return list<class-string<Component>>
     */
    public static function components(array $roots = self::APP): array
    {
        $components = [];

        foreach (ClassFinder::classes($roots, 'Livewire') as $class) {
            $reflection = new ReflectionClass($class);

            if ($reflection->isSubclassOf(Component::class) && ! $reflection->isAbstract()) {
                $components[] = $class;
            }
        }

        /** @var list<class-string<Component>> $components */
        return $components;
    }

    /**
     * Backend-relative source path of a component class.
     *
     * @param  class-string  $class
     */
    public static function pathOf(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();

        return $file === false ? '' : ltrim(substr($file, strlen(SourceFile::root())), '/');
    }
}
