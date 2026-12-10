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
    /**
     * The node each key's entry reads as, and the answer a valid validation of it gives, kept
     * while the datafile holds the same entry.
     *
     * @var array<string, array{0: mixed, 1: \stdClass, 2: array{reason: string, details: array<string, mixed>}}>
     */
    private array $nodes = [];
    /** @var \WeakMap<object, Closure> A node's validator, kept once for every handle of the instance. */
    private \WeakMap $compiled;
    /** The items of an array without items, which are strings, as one object so its validator is kept. */
    private static ?\stdClass $stringItems = null;
    /** @var array<string, bool> What was reported for the datafile of $revision, dropped for a new one. */
    private array $reported = [];
    private ?string $revision = null;
    /** How many times the instance's context or sticky values changed, counted from the first view's use. */
    private int $contextChanges = 0;
    /** @var array<int, callable> */
    private array $watching = [];

    public function __construct(Featurevisor $f)
    {
        $this->f = $f;
        $this->compiled = new \WeakMap();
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
        // Validations answer through every module phase since the evaluation contract, which
        // renamed the earlier evaluate to read, so an SDK from before has no read.
        if (!isset($captured['read'])) {
            $this->close();
            throw new \InvalidArgumentException('Featurevisor\\Schemas needs a Featurevisor SDK whose modules answer package evaluations, the release published with it or later');
        }
        $this->api = $captured;
    }

    public function close(): void
    {
        if ($this->remove !== null) ($this->remove)();
        $this->remove = null;
        foreach ($this->watching as $stop) $stop();
        $this->watching = [];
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

    /**
     * A schema's node, without compiling it, for what reads a node while compiling,
     * so a schema that references itself compiles. Null when the datafile has none.
     */
    public function node(string $key): ?\stdClass
    {
        $cached = $this->cached($key);
        return $cached === null ? null : $cached[1];
    }

    /** @return array{0: mixed, 1: \stdClass, 2: array{reason: string, details: array<string, mixed>}}|null */
    private function cached(string $key): ?array
    {
        $entry = $this->entry($key);
        if ($entry === null) return null;
        $cached = $this->nodes[$key] ?? null;
        if ($cached !== null && $cached[0] === $entry) return $cached;
        $node = Values::node($entry);
        $hash = Values::get($node, 'hash');
        $details = is_string($hash) ? ['valid' => true, 'hash' => $hash, 'issues' => []] : ['valid' => true, 'issues' => []];
        return $this->nodes[$key] = [$entry, $node, ['reason' => 'valid', 'details' => $details]];
    }

    /**
     * A node's validator, compiled once per node object for every handle of the instance.
     * Kept per store, never for the module, since two instances can share node objects
     * while their references resolve to different schemas.
     *
     * @param mixed $node
     */
    public function compile($node): Closure
    {
        if (!$node instanceof \stdClass) return Engine::compileNode($node, $this);
        return $this->compiled[$node] ??= Engine::compileNode($node, $this);
    }

    /**
     * A compiled schema by key in the current datafile, or null when it has none.
     * References resolve here, when a value is validated.
     *
     * @return array{0: \stdClass, 1: Closure, 2: array{reason: string, details: array<string, mixed>}}|null The
     *     schema's node, its validator, and what a validation of its rules answers when they pass, valid, the
     *     schema's hash and no issues, shared by every valid validation of the entry.
     */
    public function resolve(string $key): ?array
    {
        $cached = $this->cached($key);
        return $cached === null ? null : [$cached[1], $this->compile($cached[1]), $cached[2]];
    }

    /**
     * Runs the callback in a read of the schema, as a getter runs a flag's: modules'
     * beforeEvaluation sees type schema and the key, and every condition reads the context
     * they leave. Conditions read through the SDK, so a segment means in a schema what it
     * means in a flag. Nothing is observed, for what answers nothing on its own, such as a
     * field's description. The callback gets the context and a matcher of conditions and an
     * input reader.
     *
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function read(string $schema, array $context, Closure $callback)
    {
        return ($this->api['read'])(['type' => 'schema', 'key' => $schema, 'context' => $context], static function (PackageEvaluationScope $scope) use ($callback) {
            return $callback($scope->getContext(), static function ($conditions, Closure $reader) use ($scope): bool {
                return $scope->matchConditions($conditions, ['input' => $reader]);
            });
        });
    }

    /**
     * Runs the callback in the schema's evaluation, through every module phase, as read does
     * and then afterEvaluation and observeEvaluation, so modules see the validation. The
     * callback answers the reason and details. A condition that fails, such as one reading a
     * dependency cycle, makes the answer error, and is thrown on from every later condition,
     * so the callback stops there. An error of the application's own that the callback throws,
     * such as a translator's, is thrown again once modules have seen the evaluation fail.
     *
     * @param array<string, mixed> $context
     * @param Closure(array<string, mixed>, Closure): array{reason: string, details: array<string, mixed>} $callback
     * @return array<string, mixed> The schema's evaluation.
     */
    public function evaluate(string $schema, array $context, Closure $callback): array
    {
        // Whether a condition failed, and an error of the application's own the callback threw.
        $state = (object) ['conditionFailed' => false, 'thrown' => null];
        $evaluation = ($this->api['evaluate'])(['type' => 'schema', 'key' => $schema, 'context' => $context], static function (PackageEvaluationScope $scope) use ($callback, $state) {
            try {
                return $callback($scope->getContext(), static function ($conditions, Closure $reader) use ($scope, $state): bool {
                    try {
                        return $scope->matchConditions($conditions, ['input' => $reader]);
                    } catch (\Throwable $error) {
                        $state->conditionFailed = true;
                        throw $error;
                    }
                });
            } catch (\Throwable $error) {
                if ($state->conditionFailed === false) $state->thrown = $error;
                throw $error;
            }
        });
        if ($state->thrown instanceof \Throwable) throw $state->thrown;
        return $evaluation;
    }

    /**
     * A number that changes when the instance's context or sticky values do, which a view's
     * conditions read. It listens from its first call on, so an instance without a view never
     * makes the SDK work out what changed.
     */
    public function contextVersion(): int
    {
        if ($this->watching === []) {
            foreach (['context_set', 'sticky_features_set', 'sticky_variables_set'] as $event) {
                $this->watching[] = $this->f->on($event, function (): void {
                    $this->contextChanges++;
                });
            }
        }
        return $this->contextChanges;
    }

    /** Whether an id is new for the current datafile, and notes it. */
    private function once(string $id): bool
    {
        $revision = (string) ($this->api['getRevision'])();
        if ($revision !== $this->revision) {
            $this->revision = $revision;
            $this->reported = [];
        }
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
            'message' => 'Schema '.Values::quote($schema).' fails the value closed, since the value is nested more than '
                .Engine::MAX_REFERENCE_DEPTH.' references deep.',
            'details' => ['schemaKey' => $schema],
        ]);
    }

    /** A check in code, or an option source's lookup, that threw: the value fails closed, said once per check. */
    public function checkFailed(string $schema, string $check, string $path, \Throwable $error): void
    {
        if (!$this->once("check\0".$schema."\0".$check)) return;
        ($this->api['reportDiagnostic'])([
            'level' => 'error',
            'code' => 'schema_check_error',
            'message' => 'Check '.Values::quote($check).' of schema '.Values::quote($schema).' threw or rejected, so the value it checks fails closed.',
            'originalError' => $error,
            'details' => ['schemaKey' => $schema, 'check' => $check, 'path' => $path],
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
     * @param array<int, string> $mpath Where the root sits in message paths, with the scopes around it.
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
            $required = false;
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
                $target = $resolver->node($key);
                $resolved = $adjust !== null ? $adjust($target, $value) : $target;
            }
            if (Values::isList(Values::get($resolved, 'oneOf'))) return null;

            if ($step->kind === PathStep::KEY) {
                $properties = Values::get($resolved, 'properties');
                // A key `required` lists is required whatever `properties` holds.
                $listed = Values::get($resolved, 'required');
                $required = Values::isList($listed) && in_array($step->key, $listed, true);
                if (Values::has($properties, (string) $step->key)) {
                    $node = $properties->{$step->key};
                    $mpath[] = (string) $step->key;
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
                $node = Values::has($resolved, 'items') ? $resolved->items : self::stringItems();
                $mpath[] = '[]';
                if ($inView) $value = $step->kind === PathStep::INDEX && Values::isList($value) ? ($value[$step->index] ?? null) : null;
            }
        }
        return new Location($node, $mpath, $scopes, $value, $required);
    }

    private static function stringItems(): \stdClass
    {
        return self::$stringItems ??= (object) ['type' => 'string'];
    }
}
