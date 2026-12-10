<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * One parsed PHP file (or a snippet given with a virtual path), with the questions the
 * architecture rules ask of it. Names are fully resolved through the file's `use` statements.
 *
 * Paths are relative to the backend root with forward slashes, e.g. `app/Modules/People/Models/X.php`.
 */
final class SourceFile
{
    /** Functions that return a float, or (settype) can make one. */
    private const array FLOAT_FUNCTIONS = [
        'floatval', 'doubleval', 'settype', 'round', 'floor', 'ceil', 'fdiv', 'fmod', 'fpow', 'number_format', 'pow', 'sqrt',
        'exp', 'expm1', 'log', 'log10', 'log1p', 'pi', 'hypot', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2',
        'sinh', 'cosh', 'tanh', 'asinh', 'acosh', 'atanh', 'deg2rad', 'rad2deg', 'lcg_value', 'microtime',
        'array_sum', 'array_product',
    ];

    /** Functions that call a callable they are given, which may be a banned function's name as a string. */
    private const array CALLABLE_TAKERS = [
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'array_map',
        'array_filter', 'array_reduce', 'array_walk', 'array_walk_recursive', 'usort', 'uasort', 'uksort', 'iterator_apply',
    ];

    /** @var list<Node>|null */
    private ?array $ast = null;

    /** @var array<string, list<self>> */
    private static array $cache = [];

    /** @var array<string, self> one file per path for every cached() set, so each is parsed once in the test file */
    private static array $byPath = [];

    /** The test file (its class) the cache is kept for (keepFor()). */
    private static ?string $keptFor = null;

    public function __construct(public readonly string $path, private readonly string $code) {}

    public static function snippet(string $path, string $code): self
    {
        return new self($path, '<?php '.$code);
    }

    /**
     * Every `.php` file under the given backend-relative directories (missing ones are skipped), each the run's one
     * instance for its path (a file read once, parsed once).
     *
     * @param  list<string>  $directories
     * @param  list<string>  $excludePaths  backend-relative paths (files or directory prefixes) to leave out
     * @return list<self>
     */
    public static function in(array $directories, array $excludePaths = []): array
    {
        $root = self::root();
        $files = [];

        foreach ($directories as $directory) {
            if (! is_dir($root.'/'.$directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');

                foreach ($excludePaths as $excluded) {
                    if ($relative === $excluded || str_starts_with($relative, rtrim($excluded, '/').'/')) {
                        continue 2;
                    }
                }

                // One file, with its parsed tree, per path for the test file (simplify C16 #16; keepFor()): a second tree of a file
                // another rule parsed is what outgrew 512 MB at C6 and C15.
                if (! isset(self::$byPath[$relative])) {
                    $code = file_get_contents($file->getPathname());
                    self::$byPath[$relative] = new self($relative, $code === false ? '' : $code);
                }
                $files[$relative] = self::$byPath[$relative];
            }
        }

        ksort($files);

        return array_values($files);
    }

    /**
     * `in()` memoised for the test file (keepFor()), so its many rules parse each file once: the sets overlap (`app` and
     * `app/Modules`), and share one file, with its parsed tree, per path. (A tree per set outgrew a 512 MB parallel
     * worker at C7a.)
     *
     * @param  list<string>  $directories
     * @return list<self>
     */
    public static function cached(array $directories): array
    {
        return self::$cache[implode('|', $directories)] ??= self::in($directories);
    }

    /**
     * Keeps the files cached() and in() hold, with their parsed trees, for the test file $testClass only: when a test of
     * another file starts, they are let go (Pest.php, before every test). The trees of the whole source come to several
     * hundred MB; held for the rest of a serial run, they took it past its 1 GB in DemoBooksTest's PDF fonts (final fix
     * wave item 6). A later file that reads the source parses it again, once.
     */
    public static function keepFor(string $testClass): void
    {
        if (self::$keptFor === $testClass) {
            return;
        }
        self::$keptFor = $testClass;
        if (self::$byPath !== []) {
            self::$cache = [];
            self::$byPath = [];
            // Hand the freed memory back, not only to PHP's own allocator: a heap left this size, in pieces, still
            // counts against the memory limit, and a later large allocation (a PDF's fonts) cannot reuse the pieces.
            gc_collect_cycles();
            gc_mem_caches();
        }
    }

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** The namespace-qualified name of the first class-like declared in the file, if any. */
    public function className(): ?string
    {
        foreach ($this->find(Node\Stmt\ClassLike::class) as $class) {
            if ($class instanceof Node\Stmt\ClassLike && $class->namespacedName !== null) {
                return $class->namespacedName->toString();
            }
        }

        return null;
    }

    /**
     * Every class-like name the file refers to (imports, new, static calls, extends, type hints, attributes...).
     *
     * @return list<array{name: string, line: int}>
     */
    public function references(): array
    {
        $references = [];

        foreach ($this->find(Name::class) as $name) {
            if ($name instanceof Name) {
                $resolved = $name->getAttribute('resolvedName');
                $text = $resolved instanceof Name ? $resolved->toString() : $name->toString();
                $references[] = ['name' => ltrim($text, '\\'), 'line' => $name->getStartLine()];
            }
        }

        return $references;
    }

    /**
     * @return list<array{class: string, method: string, line: int}>
     */
    public function staticCalls(): array
    {
        $calls = [];

        foreach ($this->find(StaticCall::class) as $call) {
            if ($call instanceof StaticCall && $call->class instanceof Name && $call->name instanceof Identifier) {
                $resolved = $call->class->getAttribute('resolvedName');
                $class = $resolved instanceof Name ? $resolved->toString() : $call->class->toString();
                $calls[] = ['class' => ltrim($class, '\\'), 'method' => $call->name->toString(), 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Static calls with how many arguments each was given.
     *
     * @return list<array{class: string, method: string, line: int, arguments: int}>
     */
    public function staticCallsWithArguments(): array
    {
        $calls = [];

        foreach ($this->find(StaticCall::class) as $call) {
            if ($call instanceof StaticCall && $call->class instanceof Name && $call->name instanceof Identifier) {
                $resolved = $call->class->getAttribute('resolvedName');
                $class = $resolved instanceof Name ? $resolved->toString() : $call->class->toString();
                $calls[] = ['class' => ltrim($class, '\\'), 'method' => $call->name->toString(), 'line' => $call->getStartLine(), 'arguments' => count($call->args)];
            }
        }

        return $calls;
    }

    /**
     * Calls of `$this->{$property}->{$method}(...)`, each argument as the fully qualified class constant it names
     * (`App\X::NAME`), or null when it is anything else.
     *
     * @return list<array{line: int, constants: list<string|null>}>
     */
    public function propertyCallConstants(string $property, string $method): array
    {
        // Most files make no such call: skip them unparsed.
        if (! str_contains($this->code, $property.'->'.$method.'(')) {
            return [];
        }

        $calls = [];

        foreach ($this->find(MethodCall::class) as $call) {
            if (! $call instanceof MethodCall || ! $call->name instanceof Identifier || $call->name->toString() !== $method
                || ! $call->var instanceof Node\Expr\PropertyFetch || ! $call->var->name instanceof Identifier
                || $call->var->name->toString() !== $property || ! $call->var->var instanceof Node\Expr\Variable || $call->var->var->name !== 'this') {
                continue;
            }

            $constants = [];
            foreach ($call->args as $arg) {
                $value = $arg instanceof Node\Arg ? $arg->value : null;
                if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier) {
                    $resolved = $value->class->getAttribute('resolvedName');
                    $class = $resolved instanceof Name ? $resolved->toString() : $value->class->toString();
                    $constants[] = ltrim($class, '\\').'::'.$value->name->toString();
                } else {
                    $constants[] = null;
                }
            }
            $calls[] = ['line' => $call->getStartLine(), 'constants' => $constants];
        }

        return $calls;
    }

    /**
     * Instance method calls, with the receiver when it is itself a call (to spot `now()->toDateString()`).
     *
     * @return list<array{method: string, line: int, receiver: string|null}>
     */
    public function methodCalls(): array
    {
        $calls = [];

        foreach ($this->find(Node\Expr\CallLike::class) as $call) {
            if (($call instanceof MethodCall || $call instanceof NullsafeMethodCall) && $call->name instanceof Identifier) {
                $receiver = null;

                if ($call->var instanceof FuncCall && $call->var->name instanceof Name) {
                    $receiver = $call->var->name->getLast().'()';
                } elseif ($call->var instanceof StaticCall && $call->var->class instanceof Name && $call->var->name instanceof Identifier) {
                    $receiver = $call->var->class->getLast().'::'.$call->var->name->toString().'()';
                }

                $calls[] = ['method' => $call->name->toString(), 'line' => $call->getStartLine(), 'receiver' => $receiver];
            }
        }

        return $calls;
    }

    /**
     * Instance method calls with the root of the chain they hang off. `$a->b()->c()` gives, for `c`, root
     * `variable` at depth 1; `Model::query()->where()->update()` gives, for `update`, root
     * `static:App\...\Model::query` at depth 1; `now()->toDateString()` gives root `function:now` at depth 0.
     *
     * @return list<array{method: string, line: int, root: string, depth: int}> depth: calls between root and this one
     */
    public function chainedCalls(): array
    {
        $calls = [];

        foreach ($this->find(Node\Expr\CallLike::class) as $call) {
            if (! ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) || ! $call->name instanceof Identifier) {
                continue;
            }

            $node = $call->var;
            $depth = 0;

            while ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
                $depth++;
                $node = $node->var;
            }

            if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
                $resolved = $node->class->getAttribute('resolvedName');
                $class = $resolved instanceof Name ? $resolved->toString() : $node->class->toString();
                $root = 'static:'.ltrim($class, '\\').'::'.$node->name->toString();
            } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
                $root = 'function:'.$node->name->getLast();
            } elseif ($node instanceof Node\Expr\Variable || $node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\StaticPropertyFetch) {
                $root = 'variable';
            } else {
                $root = 'other';
            }

            $calls[] = ['method' => $call->name->toString(), 'line' => $call->getStartLine(), 'root' => $root, 'depth' => $depth];
        }

        return $calls;
    }

    /**
     * Calls of `__()`, `trans()` and `trans_choice()`: the key when it is a string literal, else null.
     *
     * @return list<array{key: string|null, line: int}>
     */
    public function translationCalls(): array
    {
        $calls = [];

        foreach ($this->find(FuncCall::class) as $call) {
            if ($call instanceof FuncCall && $call->name instanceof Name && in_array($call->name->getLast(), ['__', 'trans', 'trans_choice'], true)) {
                $first = $call->args[0] ?? null;
                $value = $first instanceof Node\Arg ? $first->value : null;
                $calls[] = ['key' => $value instanceof String_ ? $value->value : null, 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * `new X(...)` and `X::make(...)`-free constructions of a class, with one argument's literal string value
     * (null when that argument is missing or not a literal).
     *
     * @return list<array{literal: string|null, line: int}>
     */
    public function constructions(string $class, int $argument): array
    {
        $found = [];

        foreach ($this->find(Node\Expr\New_::class) as $new) {
            if (! $new instanceof Node\Expr\New_ || ! $new->class instanceof Name) {
                continue;
            }

            $resolved = $new->class->getAttribute('resolvedName');
            $name = $resolved instanceof Name ? $resolved->toString() : $new->class->toString();

            if (ltrim($name, '\\') !== $class) {
                continue;
            }

            $arg = $new->args[$argument] ?? null;
            $value = $arg instanceof Node\Arg ? $arg->value : null;
            $found[] = ['literal' => $value instanceof String_ ? $value->value : null, 'line' => $new->getStartLine()];
        }

        return $found;
    }

    /**
     * Names of the properties the file's classes declare (not promoted ones).
     *
     * @return list<array{name: string, line: int}>
     */
    public function declaredProperties(): array
    {
        $found = [];

        foreach ($this->find(Node\Stmt\Property::class) as $property) {
            if ($property instanceof Node\Stmt\Property) {
                foreach ($property->props as $item) {
                    $found[] = ['name' => $item->name->toString(), 'line' => $property->getStartLine()];
                }
            }
        }

        return $found;
    }

    /** Whether the first class's constructor calls parent::__construct(); null when it declares no constructor. */
    public function constructorCallsParent(): ?bool
    {
        foreach ($this->find(Class_::class) as $class) {
            $constructor = $class instanceof Class_ ? $class->getMethod('__construct') : null;

            if ($constructor === null) {
                return null;
            }

            foreach ((new NodeFinder)->findInstanceOf($constructor->stmts ?? [], StaticCall::class) as $call) {
                if ($call->class instanceof Name && $call->class->toString() === 'parent'
                    && $call->name instanceof Identifier && $call->name->toString() === '__construct') {
                    return true;
                }
            }

            return false;
        }

        return null;
    }

    /**
     * Plain function calls such as `env()` or `today()`, by their last name segment.
     *
     * @return list<array{name: string, line: int}>
     */
    public function functionCalls(): array
    {
        $calls = [];

        foreach ($this->find(FuncCall::class) as $call) {
            if ($call instanceof FuncCall && $call->name instanceof Name) {
                $calls[] = ['name' => $call->name->getLast(), 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Calls of a method or static method named $method (`Storage::disk('x')`, `$manager->disk('x')`) whose first
     * argument is a string literal, with that string.
     *
     * @return list<array{argument: string, line: int}>
     */
    public function callsWithStringArgument(string $method): array
    {
        $calls = [];

        foreach ($this->find(Node\Expr\CallLike::class) as $call) {
            if (! ($call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall)
                || ! $call->name instanceof Identifier || strtolower($call->name->toString()) !== strtolower($method)) {
                continue;
            }
            $first = $call->args[0] ?? null;
            if ($first instanceof Node\Arg && $first->value instanceof String_) {
                $calls[] = ['argument' => $first->value->value, 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Every numeric literal (an int in any base, with or without `_`, or a float) whose value is not in $allowed, and
     * every numeric string (`'0.05'`, `'12'`: rates are decimal strings) that is not one of them written as a string,
     * with its line. A negative number is a unary minus on its literal, so `-1` is the literal 1.
     *
     * @param  list<int>  $allowed
     * @return list<array{value: string, line: int}>
     */
    public function numericLiterals(array $allowed): array
    {
        $literals = [];
        $allowedStrings = array_map(strval(...), $allowed);

        foreach ($this->find(Node::class) as $node) {
            $value = match (true) {
                ($node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_) && ! in_array($node->value, $allowed, true) => (string) $node->value,
                $node instanceof String_ && is_numeric($node->value) && ! in_array($node->value, $allowedStrings, true) => "'{$node->value}'",
                default => null,
            };
            if ($value !== null) {
                $literals[] = ['value' => $value, 'line' => $node->getStartLine()];
            }
        }

        return $literals;
    }

    /**
     * The ways a float enters the code that the syntax tree shows: a `float` type (on a property, parameter or
     * return), a `(float)` cast, a float literal, `/` and `/=`, `**` and `**=` (a negative power is a float), the
     * functions and constants that give one, and any call through a variable function name (`$f = 'round'`).
     * A banned function handed by name to call_user_func, array_map, usort and the like counts too. `is_float()` is
     * allowed: it only asks. Not complete by construction: arithmetic on numeric-string operands (`'1' / '3'`) looks
     * like any other expression here, and PHPStan's types are what catch it; nor can the tree tell that
     * `abs(PHP_INT_MIN)` is a float (Money guards that case itself).
     *
     * @return list<array{what: string, line: int}>
     */
    public function floatUses(): array
    {
        $uses = [];

        foreach ($this->find(Node::class) as $node) {
            $what = match (true) {
                $node instanceof Identifier && strtolower($node->name) === 'float' => 'the float type',
                $node instanceof Node\Expr\Cast\Double => 'a float cast',
                $node instanceof Node\Scalar\Float_ => 'a float literal',
                $node instanceof Node\Expr\BinaryOp\Div, $node instanceof Node\Expr\AssignOp\Div => 'division',
                $node instanceof Node\Expr\BinaryOp\Pow, $node instanceof Node\Expr\AssignOp\Pow => 'a power',
                $node instanceof FuncCall && ! $node->name instanceof Name => 'a call through a variable function name',
                $node instanceof FuncCall && in_array(strtolower($node->name->getLast()), self::FLOAT_FUNCTIONS, true) => $node->name->getLast().'()',
                $node instanceof FuncCall && in_array(strtolower($node->name->getLast()), self::CALLABLE_TAKERS, true) => self::floatCallable($node),
                $node instanceof Node\Expr\ConstFetch && self::isFloatConstant($node->name->getLast()) => 'the '.$node->name->getLast().' constant',
                default => null,
            };

            if ($what !== null) {
                $uses[] = ['what' => $what, 'line' => $node->getStartLine()];
            }
        }

        return $uses;
    }

    /**
     * Lines where a `->chhetrum` (or `?->chhetrum`) read is an operand of arithmetic: `+ - * / % **`, their compound
     * assignments, or a unary minus. Comparing, casting, passing or storing it is not arithmetic.
     *
     * @return list<int>
     */
    public function chhetrumArithmetic(): array
    {
        $isChhetrum = fn (Node $node): bool => ($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch)
            && $node->name instanceof Identifier && $node->name->name === 'chhetrum';
        $arithmetic = [
            Node\Expr\BinaryOp\Plus::class, Node\Expr\BinaryOp\Minus::class, Node\Expr\BinaryOp\Mul::class,
            Node\Expr\BinaryOp\Div::class, Node\Expr\BinaryOp\Mod::class, Node\Expr\BinaryOp\Pow::class,
        ];
        $assigning = [
            Node\Expr\AssignOp\Plus::class, Node\Expr\AssignOp\Minus::class, Node\Expr\AssignOp\Mul::class,
            Node\Expr\AssignOp\Div::class, Node\Expr\AssignOp\Mod::class, Node\Expr\AssignOp\Pow::class,
        ];
        $lines = [];

        foreach ($this->find(Node::class) as $node) {
            $operands = match (true) {
                $node instanceof Node\Expr\BinaryOp && in_array($node::class, $arithmetic, true) => [$node->left, $node->right],
                $node instanceof Node\Expr\AssignOp && in_array($node::class, $assigning, true) => [$node->var, $node->expr],
                $node instanceof Node\Expr\UnaryMinus => [$node->expr],
                default => [],
            };

            if (array_filter($operands, $isChhetrum) !== []) {
                $lines[] = $node->getStartLine();
            }
        }

        return $lines;
    }

    /**
     * Lines that write `decided_by_user_id`: an array item keyed by it (forceFill, update, create) or an assignment
     * to the property. Reading it, or naming it in a list, is not a write.
     *
     * @return list<int>
     */
    public function decisionWrites(): array
    {
        $lines = [];

        foreach ($this->find(Node::class) as $node) {
            $writes = match (true) {
                $node instanceof Node\ArrayItem => $node->key instanceof String_ && $node->key->value === 'decided_by_user_id',
                $node instanceof Node\Expr\Assign => ($node->var instanceof Node\Expr\PropertyFetch || $node->var instanceof Node\Expr\NullsafePropertyFetch)
                    && $node->var->name instanceof Identifier && $node->var->name->name === 'decided_by_user_id',
                default => false,
            };

            if ($writes) {
                $lines[] = $node->getStartLine();
            }
        }

        return $lines;
    }

    /** `sqrt() as a callable` when a callable-taking call is handed a banned function's name as a string literal. */
    private static function floatCallable(FuncCall $call): ?string
    {
        foreach ($call->getArgs() as $arg) {
            if ($arg->value instanceof String_ && in_array(strtolower($arg->value->value), self::FLOAT_FUNCTIONS, true)) {
                return $arg->value->value.'() as a callable';
            }
        }

        return null;
    }

    private static function isFloatConstant(string $name): bool
    {
        return str_starts_with($name, 'M_') || str_starts_with($name, 'PHP_FLOAT_') || in_array($name, ['INF', 'NAN'], true);
    }

    /**
     * Text of every string literal (including the literal parts of heredocs and interpolated strings).
     *
     * @return list<string>
     */
    public function strings(): array
    {
        $strings = [];

        foreach ($this->find(Node::class) as $node) {
            if ($node instanceof String_ || $node instanceof InterpolatedStringPart) {
                $strings[] = $node->value;
            }
        }

        return $strings;
    }

    /**
     * Public properties (declared or promoted) with whether each carries the attribute.
     *
     * @param  class-string  $attribute
     * @return list<array{name: string, locked: bool, line: int}>
     */
    public function publicProperties(string $attribute): array
    {
        $found = [];

        foreach ($this->find(Class_::class) as $class) {
            if (! $class instanceof Class_) {
                continue;
            }

            foreach ($class->getProperties() as $property) {
                if ($property->isPublic()) {
                    foreach ($property->props as $item) {
                        $found[] = ['name' => $item->name->toString(), 'locked' => self::hasAttribute($property->attrGroups, $attribute), 'line' => $property->getStartLine()];
                    }
                }
            }

            $constructor = $class->getMethod('__construct');

            if ($constructor === null) {
                continue;
            }

            foreach ($constructor->params as $param) {
                // Promoted when it has any modifier; public unless marked private or protected (`readonly string $id` is public).
                $hidden = ($param->flags & (Class_::MODIFIER_PRIVATE | Class_::MODIFIER_PROTECTED)) !== 0;

                if ($param->flags !== 0 && ! $hidden && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $found[] = ['name' => $param->var->name, 'locked' => self::hasAttribute($param->attrGroups, $attribute), 'line' => $param->getStartLine()];
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<Node\AttributeGroup>  $groups
     */
    private static function hasAttribute(array $groups, string $attribute): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attr) {
                $resolved = $attr->name->getAttribute('resolvedName');
                $name = $resolved instanceof Name ? $resolved->toString() : $attr->name->toString();

                if (ltrim($name, '\\') === $attribute) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The public static methods of the file's classes, each with the static calls in its body as "Class::method"
     * (`self::` and `static::` read as the class itself): a posting recipe and the recipes it builds on.
     *
     * @return array<string, list<string>> "Class::method" => the static calls it makes
     */
    public function publicStaticMethods(): array
    {
        $methods = [];
        foreach ($this->find(Class_::class) as $class) {
            if (! $class instanceof Class_ || $class->namespacedName === null) {
                continue;
            }
            $name = $class->namespacedName->toString();
            foreach ($class->getMethods() as $method) {
                if (! $method->isPublic() || ! $method->isStatic()) {
                    continue;
                }
                $calls = [];
                foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], StaticCall::class) as $call) {
                    if ($call->class instanceof Name && $call->name instanceof Identifier) {
                        $resolved = $call->class->getAttribute('resolvedName');
                        $target = in_array($call->class->toLowerString(), ['self', 'static'], true) ? $name : ltrim($resolved instanceof Name ? $resolved->toString() : $call->class->toString(), '\\');
                        $calls[] = "{$target}::{$call->name->toString()}";
                    }
                }
                $methods["{$name}::{$method->name->toString()}"] = array_values(array_unique($calls));
            }
        }

        return $methods;
    }

    /**
     * @param  class-string<Node>  $type
     * @return list<Node>
     */
    private function find(string $type): array
    {
        return array_values((new NodeFinder)->findInstanceOf($this->ast(), $type));
    }

    /**
     * @return list<Node>
     */
    private function ast(): array
    {
        if ($this->ast === null) {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($this->code);

            if ($statements === null) {
                throw new RuntimeException("Could not parse [{$this->path}].");
            }

            $traverser = new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => false]));
            $this->ast = array_values($traverser->traverse($statements));
        }

        return $this->ast;
    }
}
