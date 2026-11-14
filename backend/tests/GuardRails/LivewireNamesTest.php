<?php

declare(strict_types=1);

use Tests\Support\LivewireWalker;

/**
 * A public property named like one of `$wire`'s own methods (`on`, `get`, `set`, ...) is shadowed in the browser:
 * `wire:model="on"` reads `$wire.on`, Livewire's event listener, so the field never shows the property's value.
 * The names are read from the Livewire build in use, so an upgrade that adds one is seen here.
 *
 * @return list<string>
 */
function wireAliases(): array
{
    $js = (string) file_get_contents(base_path('vendor/livewire/livewire/dist/livewire.js'));
    preg_match('/var aliases = \{(.*?)\};/s', $js, $block);
    preg_match_all('/"([A-Za-z]+)":\s*"\$/', $block[1] ?? '', $names);

    return $names[1];
}

it('names no public property of a screen like one of $wire\'s own methods', function (): void {
    $aliases = wireAliases();
    expect($aliases)->toContain('on', 'get', 'set', 'id');

    $clashes = [];
    foreach (LivewireWalker::components() as $component) {
        foreach ((new ReflectionClass($component))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && in_array($property->getName(), $aliases, true)) {
                $clashes[] = $component.'::$'.$property->getName();
            }
        }
    }

    expect($clashes)->toBe([]);
});

/**
 * The same for an action: `wire:submit="upload"` or `wire:click="commit"` runs `$wire.upload` (the file-upload
 * helper) or `$wire.commit`, never the screen's method, and nothing on the server says why. Livewire's own methods
 * (declared in its classes) are not the screen's to rename.
 */
it('names no public method of a screen like one of $wire\'s own methods', function (): void {
    $aliases = wireAliases();
    expect($aliases)->toContain('upload', 'commit', 'call');

    $clashes = [];
    foreach (LivewireWalker::components() as $component) {
        foreach ((new ReflectionClass($component))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! str_starts_with($method->getDeclaringClass()->getName(), 'Livewire\\') && in_array($method->getName(), $aliases, true)) {
                $clashes[] = $component.'::'.$method->getName().'()';
            }
        }
    }

    expect($clashes)->toBe([]);
});
