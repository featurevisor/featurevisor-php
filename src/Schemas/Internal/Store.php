<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;

/**
 * What a Schemas instance reads through its Featurevisor instance: the module
 * API, and schemas compiled by the entry the datafile holds, so a datafile that
 * changes one compiles it again and references resolve at call time.
 *
 * @internal
 */
final class Store
{
    private const SECTION = 'schemas';
    private const NAME = '@featurevisor/schemas';

    /**
     * The Featurevisor instances whose schemas module holds the package's name,
     * which only one module on an instance can. Weak, so an instance nobody
     * closes is still collected.
     *
     * @var \WeakMap<Featurevisor, bool>|null
     */
    private static ?\WeakMap $named = null;

    public Featurevisor $f;
    /** @var array<string, callable> */
    public array $api;
    /** @var callable|null */
    private $remove;
    private bool $holdsName;
    /** @var array<string, array{0: mixed, 1: \stdClass, 2: Closure}> */
    private array $compiled = [];
    /** @var array<string, bool> */
    private array $reported = [];

    public function __construct(Featurevisor $f)
    {
        $this->f = $f;
        self::$named ??= new \WeakMap();
        $takesName = !isset(self::$named[$f]);
        if ($takesName) self::$named[$f] = true;
        $captured = null;
        $setup = function (array $api) use (&$captured): void {
            $captured = $api;
        };
        // A module without evaluation hooks costs evaluations nothing.
        $remove = $f->addModule($takesName ? ['name' => self::NAME, 'setup' => $setup] : ['setup' => $setup]);
        if ($remove === null && $takesName) {
            // A module of the same name was added by hand.
            unset(self::$named[$f]);
            $takesName = false;
            $remove = $f->addModule(['setup' => $setup]);
        }
        $this->holdsName = $takesName;
        $this->remove = $remove;
        if (!is_array($captured) || !isset($captured['getEntry'], $captured['evaluate'])) {
            $this->close();
            throw new \InvalidArgumentException('Featurevisor\\Schemas needs a Featurevisor instance that is open, with modules that read datafile sections');
        }
        $this->api = $captured;
    }

    public function close(): void
    {
        if ($this->remove !== null) ($this->remove)();
        $this->remove = null;
        if ($this->holdsName && self::$named !== null) unset(self::$named[$this->f]);
        $this->holdsName = false;
    }

    /** @return mixed The entry as the datafile holds it, or null. */
    public function entry(string $key)
    {
        $value = ($this->api['getEntry'])(self::SECTION, $key);
        return $value instanceof \stdClass || (is_array($value) && !Values::isList($value)) ? $value : null;
    }

    /** @return array<int, string> */
    public function keys(): array
    {
        $keys = ($this->api['getEntryKeys'])(self::SECTION);
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** What changes when the schema does, through the schemas it references too, since its hash covers them. */
    public function version(string $key): ?string
    {
        $entry = $this->entry($key);
        if ($entry === null) return null;
        $hash = $entry instanceof \stdClass ? ($entry->hash ?? null) : ($entry['hash'] ?? null);
        if (is_string($hash)) return 'hash:'.$hash;
        return $entry instanceof \stdClass ? 'object:'.spl_object_id($entry) : 'array:'.md5(serialize($entry));
    }

    /** @return array{0: \stdClass, 1: Closure}|null The schema's node and validator. */
    public function resolve(string $key): ?array
    {
        $entry = $this->entry($key);
        if ($entry === null) return null;
        $cached = $this->compiled[$key] ?? null;
        if ($cached !== null && $cached[0] === $entry) return [$cached[1], $cached[2]];

        $node = Values::node($entry);
        // Stored before compiling, so a schema that references itself resolves to itself.
        $this->compiled[$key] = [$entry, $node, Engine::compileNode(new \stdClass(), $this)];
        $validate = Engine::compileNode($node, $this);
        $this->compiled[$key] = [$entry, $node, $validate];
        return [$node, $validate];
    }

    /**
     * Runs the callback in the schema's package evaluation, so modules see it as they
     * see a getter, and its conditions read the context they leave. Conditions read
     * through the SDK, so a segment means in a schema what it means in a flag. The
     * callback gets the context and a matcher of conditions and an input reader.
     *
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function evaluate(string $schema, array $context, Closure $callback)
    {
        return ($this->api['evaluate'])(['type' => 'schema', 'key' => $schema, 'context' => $context], static function (PackageEvaluationScope $scope) use ($callback) {
            return $callback($scope->getContext(), static function ($conditions, Closure $reader) use ($scope): bool {
                return $scope->matchConditions($conditions, ['input' => $reader]);
            });
        });
    }

    private function once(string $id): bool
    {
        if (isset($this->reported[$id])) return false;
        $this->reported[$id] = true;
        return true;
    }

    public function unsupportedPattern(string $pattern): void
    {
        if (!$this->once('pattern '.$pattern)) return;
        ($this->api['reportDiagnostic'])([
            'level' => 'error',
            'code' => 'schema_pattern_unsupported',
            'message' => 'Pattern '.Values::quote($pattern).' does not compile in PHP, so it fails every value.',
            'details' => ['pattern' => $pattern],
        ]);
    }

    public function mutationFailed(string $schema, ?\Throwable $error): void
    {
        if (!$this->once('mutation '.$schema)) return;
        ($this->api['reportDiagnostic'])([
            'level' => 'error',
            'code' => 'schema_mutation_error',
            'message' => 'A mutation of schema '.Values::quote($schema).' cannot be applied, so the rules it changes fail every value.',
            'originalError' => $error,
            'details' => ['schemaKey' => $schema],
        ]);
    }

    public function referenceTooDeep(string $schema): void
    {
        if (!$this->once('depth '.$schema)) return;
        ($this->api['reportDiagnostic'])([
            'level' => 'error',
            'code' => 'schema_reference_depth',
            'message' => 'Schema '.Values::quote($schema).' follows references more than '.Engine::MAX_REFERENCE_DEPTH
                .' deep, so it fails the value. A schema that references itself must read deeper into the value each time.',
            'details' => ['schemaKey' => $schema],
        ]);
    }

    /** Reports schema_not_found once per key. */
    public function reportMissing(string $key): void
    {
        if (!$this->once('missing '.$key)) return;
        ($this->api['reportDiagnostic'])([
            'level' => 'warn',
            'code' => 'schema_not_found',
            'message' => 'Schema "'.$key.'" is not in the datafile. Check that a target delivers it.',
            'details' => ['schemaKey' => $key],
        ]);
    }

    /**
     * Follows a path from a node, through references, properties, array items
     * and the values an open object allows. It stops at oneOf, and gives null for
     * a path the schema does not describe. In a view, each node on the way, and
     * each schema it references, has its matching mutations applied for the value there.
     *
     * @param mixed $root
     * @param array<int, PathStep> $steps
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     */
    public static function locate(self $resolver, $root, array $steps, array $mpath = [], array $scopes = [], ?Walk $walk = null): ?Location
    {
        $node = $root;
        $value = $walk !== null ? $walk->value : null;
        $required = false;
        foreach ($steps as $index => $step) {
            $inView = $walk !== null && $index >= $walk->start;
            $adjust = $inView ? $walk->adjust : null;
            // The node's messages, then those of each schema it references, at the same depth.
            $seen = [];
            $resolved = $adjust !== null ? $adjust($node, $value) : $node;
            while (true) {
                if (!$resolved instanceof \stdClass) return null;
                $messages = Values::get($resolved, 'messages');
                if ($messages instanceof \stdClass) $scopes[] = new Scope($messages, count($mpath));
                $key = Values::get($resolved, 'schema');
                if (!is_string($key)) break;
                if (in_array($key, $seen, true)) return null;
                $seen[] = $key;
                $target = $resolver->resolve($key);
                $resolved = $adjust !== null ? $adjust($target[0] ?? null, $value) : ($target[0] ?? null);
            }
            if (Values::isList(Values::get($resolved, 'oneOf'))) return null;

            $required = false;
            if ($step->kind === PathStep::KEY) {
                $properties = Values::get($resolved, 'properties');
                if (Values::has($properties, (string) $step->key)) {
                    $node = $properties->{$step->key};
                    $mpath[] = (string) $step->key;
                    $listed = Values::get($resolved, 'required');
                    $required = Values::isList($listed) && in_array($step->key, $listed, true);
                } elseif (Values::get($resolved, 'additionalProperties') instanceof \stdClass) {
                    $node = $resolved->additionalProperties;
                    $mpath[] = '*';
                } else {
                    return null;
                }
                if ($inView) $value = $value instanceof \stdClass && property_exists($value, (string) $step->key) ? $value->{$step->key} : null;
            } elseif ($step->kind === PathStep::VALUES) {
                if (!Values::get($resolved, 'additionalProperties') instanceof \stdClass) return null;
                $node = $resolved->additionalProperties;
                $mpath[] = '*';
                // * names no one value.
                if ($inView) $value = null;
            } else {
                // An index or []: every item of an array is described alike.
                if (Values::get($resolved, 'type') !== 'array') return null;
                $node = Values::has($resolved, 'items') ? $resolved->items : (object) ['type' => 'string'];
                $mpath[] = '[]';
                if ($inView) $value = $step->kind === PathStep::INDEX && Values::isList($value) ? ($value[$step->index] ?? null) : null;
            }
        }
        return new Location($node, $mpath, $scopes, $value, $required);
    }
}
