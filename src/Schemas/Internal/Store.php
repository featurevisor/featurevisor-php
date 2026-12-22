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
    /** How many things reported are remembered, and how many schemas the facts are kept for, before they start again. */
    private const REMEMBERED_LIMIT = 1024;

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
    /** @var array<string, bool> What was reported for the datafile held, dropped for a new one. */
    private array $reported = [];
    /** @var \WeakMap<\stdClass, bool> Whether anything a node leads to reads a value otherwise than as given. */
    private \WeakMap $behind;
    /** @var array<string, array{0: bool, 1: bool}> What every validation asks of a schema, by its key, dropped with a datafile. */
    public array $shapes = [];
    /** @var array<string, array<string, bool>> What a schema's rules say of it, by what it is and the schema's key, dropped with a datafile. */
    private array $facts = [];
    /** @var array<string, array{0: \stdClass, 1: Closure, 2: array{reason: string, details: array<string, mixed>}}> What resolve answered for each key the datafile has, dropped with a datafile. */
    private array $resolved = [];
    private int $generation = 0;
    /** @var array<string, array{0: mixed, 1: array{conditions: array<int, mixed>, sources: array<int, \stdClass>}}> What each schema reads from outside its value, by its entry. */
    private array $outside = [];
    /** @var array<string, array{0: string, 1: string, 2: string}> The version each schema last made, with what it was made from. */
    private array $fingerprints = [];
    public function __construct(Featurevisor $f)
    {
        $this->f = $f;
        $this->compiled = new \WeakMap();
        $this->behind = new \WeakMap();
        // Any value of an open object that allows any is valid, whatever its type.
        $this->compiled[self::anyValue()] = static function ($value, Run $run, Position $at): void {
        };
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
        // A validation is an evaluate, through every module phase, and a description only a read. An SDK whose evaluate
        // answers without the phases has no read.
        if (!isset($captured['read'])) {
            $this->close();
            throw new \InvalidArgumentException('Featurevisor\\Schemas needs a Featurevisor SDK whose modules answer package evaluations, the release published with it or later');
        }
        $this->api = $captured;
        // What was worked out of the schemas goes with the datafile that was set, which the instance counts, so no
        // listener makes it work out what changed.
        $this->generation = $f->datafileGeneration();
    }

    public function close(): void
    {
        if ($this->remove !== null) ($this->remove)();
        $this->remove = null;
        if ($this->holdsName && self::$named !== null) unset(self::$named[$this->f]);
        $this->holdsName = false;
    }

    /** Drops what was worked out for an earlier datafile, once a new one is in. */
    public function sync(): void
    {
        $generation = $this->f->datafileGeneration();
        if ($generation === $this->generation) return;
        $this->generation = $generation;
        $this->facts = [];
        $this->shapes = [];
        $this->starts = [];
        $this->resolved = [];
        $this->reported = [];
        $this->behind = new \WeakMap();
        // What a schema reads can come from one it references, which changes under the same node.
        $this->outside = [];
    }

    /** A number that moves whenever a datafile is set, whatever its revision, for what a handle keeps. */
    public function generation(): int
    {
        $this->sync();
        return $this->generation;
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
        if (is_string($hash)) return $hash;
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
        // An entry from JSON text is a tree of objects already, which only a datafile given as arrays needs made into one.
        $node = $entry instanceof \stdClass ? $entry : Values::node($entry);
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
        $this->sync();
        // Kept while the datafile is the one held, which a new one ends, so a read asks nothing of it.
        if (isset($this->resolved[$key])) return $this->resolved[$key];
        $cached = $this->cached($key);
        if ($cached === null) return null;
        if (count($this->resolved) >= self::REMEMBERED_LIMIT) $this->resolved = [];
        return $this->resolved[$key] = [$cached[1], $this->compile($cached[1]), $cached[2]];
    }

    /**
     * Runs the callback in a read of the schema, as a getter runs a flag's: modules'
     * beforeEvaluation sees type schema and the key, and every condition reads the context
     * they leave. Conditions read through the SDK, so a segment means in a schema what it
     * means in a flag. Nothing is observed, for what answers nothing on its own, such as a
     * field's description. The callback gets the context, a matcher of conditions with an
     * input reader, and a reader of what a keyword names.
     *
     * @param array<string, mixed> $context
     * @param Closure(array<string, mixed>, Closure, callable): mixed $callback
     * @return mixed
     */
    public function read(string $schema, array $context, Closure $callback)
    {
        return ($this->api['read'])(['type' => 'schema', 'key' => $schema, 'context' => $context], static function (PackageEvaluationScope $scope) use ($callback) {
            return $callback($scope->getContext(), static function ($conditions, Closure $reader) use ($scope): bool {
                return $scope->matchConditions($conditions, ['input' => $reader]);
            }, [$scope, 'read']);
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
     * @param Closure(array<string, mixed>, Closure, callable): array{reason: string, details: array<string, mixed>} $callback
     * @return array<string, mixed> The schema's evaluation.
     */
    public function evaluate(string $schema, array $context, Closure $callback): array
    {
        // An error of the application's own the callback threw, which is not what failed the evaluation.
        $state = (object) ['thrown' => null];
        $evaluation = ($this->api['evaluate'])(['type' => 'schema', 'key' => $schema, 'context' => $context], static function (PackageEvaluationScope $scope) use ($callback, $state) {
            try {
                return $callback($scope->getContext(), static function ($conditions, Closure $reader) use ($scope): bool {
                    return $scope->matchConditions($conditions, ['input' => $reader]);
                }, [$scope, 'read']);
            } catch (\Throwable $error) {
                if ($scope->failure() === null) $state->thrown = $error;
                throw $error;
            }
        });
        if ($state->thrown instanceof \Throwable) throw $state->thrown;
        return $evaluation;
    }

    /**
     * A number that changes when the instance's context or sticky values do, which a view's
     * conditions read, and with its datafile and modules. The SDK counts a change before any
     * listener hears of it, so one the application registered first reads the new answers.
     */
    public function contextVersion(): int
    {
        return ($this->api['getGeneration'])();
    }

    /**
     * Drops what was worked out for an earlier datafile, once a new one is in.
     */
    private function fresh(): void
    {
        $this->sync();
    }

    /** Whether an id is new for the current datafile, and notes it. */
    private function once(string $id): bool
    {
        $this->fresh();
        if (isset($this->reported[$id])) return false;
        // Keys a request names can be anything, so what is remembered is bounded, and told again past it.
        if (count($this->reported) >= self::REMEMBERED_LIMIT) $this->reported = [];
        $this->reported[$id] = true;
        return true;
    }

    /**
     * What a schema's rules say of it, worked out once per datafile, by what it is and the schema's key.
     * Asked on every validation, so it makes no text to look one up, and no closure.
     */
    private function know(string $name, string $key): bool
    {
        $node = $this->node($key);
        // A key the datafile lacks is asked for by whoever names it, so nothing is kept for it.
        if ($node === null) return false;
        if (count($this->facts[$name] ?? []) >= self::REMEMBERED_LIMIT) $this->facts[$name] = [];
        $found = $name === 'static' ? Views::isStatic($node, $this)
            : ($name === 'values' ? Views::readsValues($node, $this)
            : ($name === 'input' ? Reading::readsInput($node, $this)
            : ($name === 'always' ? Views::alwaysChanges($node, $this) : ($name === 'entries' ? Views::holdsEntries($node, $this) : ($name === 'formAgain' ? Views::readsFormAgain($node, $this) : ($name === 'contextMutates' ? Views::contextMutates($node, $this) : Views::followsContext($node, $this)))))));
        return $this->facts[$name][$key] = $found;
    }

    /**
     * What every validation asks of a schema at once: whether it reads a value otherwise than as given, and whether it
     * has mutations that always apply.
     *
     * @return array{0: bool, 1: bool}
     */
    public function shape(string $key): array
    {
        $this->sync();
        if (isset($this->shapes[$key])) return $this->shapes[$key];
        $shape = [$this->readsInput($key), $this->alwaysChanges($key) || $this->contextMutates($key)];
        if ($this->node($key) === null) return $shape;
        if (count($this->shapes) >= self::REMEMBERED_LIMIT) $this->shapes = [];
        return $this->shapes[$key] = $shape;
    }

    /**
     * Whether a schema's rules cannot differ between values, rows or contexts: nothing in it has mutations,
     * variants or a keyword that reads. What describes one field is then the same for every row.
     */
    public function isStatic(string $key): bool
    {
        $this->sync();
        return $this->facts['static'][$key] ?? $this->know('static', $key);
    }

    /**
     * What starting a field takes, kept by the schema and the field's path with `[]` for every row, for a
     * schema that is static, and dropped with a datafile.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public array $starts = [];

    /** Whether a schema's keywords read values, at any node and through references, so its description follows the context. */
    public function readsValues(string $key): bool
    {
        $this->sync();
        return $this->facts['values'][$key] ?? $this->know('values', $key);
    }

    /** Whether what a node leads to can read a value otherwise than as given, worked out once per node and datafile. */
    public function readsBehind(\stdClass $node): bool
    {
        $this->sync();
        return $this->behind[$node] ??= Reading::readsInput($node, $this);
    }

    /** Whether a schema can read a value otherwise than as given: an excluded field, a blank one or trimmed text. */
    public function readsInput(string $key): bool
    {
        $this->sync();
        return $this->facts['input'][$key] ?? $this->know('input', $key);
    }

    /** Whether a schema has mutations at any depth, which a form read once may bring fields for. */
    public function readsFormAgain(string $key): bool
    {
        $this->sync();
        return $this->facts['formAgain'][$key] ?? $this->know('formAgain', $key);
    }

    /** Whether a schema has `issues` entries, which a view's field judges on the whole input. */
    public function holdsEntries(string $key): bool
    {
        $this->sync();
        return $this->facts['entries'][$key] ?? $this->know('entries', $key);
    }

    /** Whether a schema has mutations whose conditions read the context alone, which a handle outside a view follows. */
    public function contextMutates(string $key): bool
    {
        $this->sync();
        return $this->facts['contextMutates'][$key] ?? $this->know('contextMutates', $key);
    }

    /** Whether a schema has mutations that always apply, which a handle outside a view describes it with. */
    public function alwaysChanges(string $key): bool
    {
        $this->sync();
        return $this->facts['always'][$key] ?? $this->know('always', $key);
    }

    /** Whether what a schema says or accepts follows the context, through what its rules read. */
    public function followsContext(string $key): bool
    {
        $this->sync();
        return $this->facts['context'][$key] ?? $this->know('context', $key);
    }

    /**
     * The same as version, and with the context for a schema whose rules read it, for what renders with the schema.
     */
    public function contextualVersion(string $key, array $context = []): ?string
    {
        $version = $this->version($key);
        if ($version === null || !$this->followsContext($key)) return $version;
        // Worked out again only once the context, a sticky value or the datafile has changed.
        $stamp = $this->contextVersion().' '.$this->f->datafileGeneration().' '.json_encode(Values::native($context), JSON_PARTIAL_OUTPUT_ON_ERROR);
        $kept = $this->fingerprints[$key] ?? null;
        if ($kept !== null && $kept[0] === $version && $kept[1] === $stamp) return $kept[2];
        $node = $this->entry($key);
        $fact = $this->outside[$key] ?? null;
        if ($fact === null || $fact[0] !== $node) {
            if (count($this->outside) >= self::REMEMBERED_LIMIT) $this->outside = [];
            $fact = $this->outside[$key] = [$node, Views::outsideReadsOf($this->node($key), $this)];
        }
        $reads = $fact[1];
        $none = static fn(string $path) => Values::absent();
        $answers = $this->read($key, $context, static function (array $found, Closure $match, callable $read) use ($reads, $none): array {
            $answer = static function (callable $work) {
                try {
                    $value = $work();
                    return $value === Values::absent() ? '~' : $value;
                } catch (\Throwable $error) {
                    return 'error';
                }
            };
            $made = [];
            foreach ($reads['conditions'] as $conditions) $made[] = $answer(static fn() => $match($conditions, $none));
            foreach ($reads['sources'] as $source) $made[] = $answer(static fn() => $read($source));
            return $made;
        });
        $made = $version.' '.hash('fnv1a32', (string) json_encode(Values::native($answers), JSON_PARTIAL_OUTPUT_ON_ERROR));
        if (count($this->fingerprints) >= self::REMEMBERED_LIMIT) $this->fingerprints = [];
        $this->fingerprints[$key] = [$version, $stamp, $made];
        return $made;
    }

    /**
     * Says why a schema fails values closed, once per datafile as an error diagnostic. A limit that is
     * skipped says so each time, at debug, for telemetry that counts the validations that run without one.
     *
     * @param array<string, mixed> $failure code and schema, with what the code names: pattern, error, check, path, keyword, format, read
     */
    public function fail(array $failure): void
    {
        $code = $failure['code'];
        $schema = (string) ($failure['schema'] ?? '');
        $keyword = $failure['keyword'] ?? null;
        $read = $failure['read'] ?? null;
        $format = $failure['format'] ?? null;
        $construct = $failure['construct'] ?? null;
        $name = Values::quote($schema);
        if ($code === 'schema_read_skipped') {
            ($this->api['reportDiagnostic'])([
                'level' => 'debug',
                'code' => $code,
                'message' => 'Schema '.$name.' validated without '.$keyword.', since '.$read.' has no value.',
                'details' => ['schemaKey' => $schema, 'keyword' => $keyword, 'read' => $read],
            ]);
            return;
        }
        $pattern = $failure['pattern'] ?? null;
        $check = $failure['check'] ?? null;
        // A pattern fails alike in every schema, so it is reported once whichever carries it.
        if (!$this->once((string) json_encode([$code, $schema, $pattern, $check, $keyword, $format, $read, $construct]))) return;
        switch ($code) {
            case 'schema_pattern_unsupported':
                $message = 'Pattern '.Values::quote((string) $pattern).' does not compile in PHP, so it fails every value.';
                break;
            case 'schema_mutation_error':
                $message = 'A mutation of schema '.$name.' cannot be applied, so the rules it changes fail every value.';
                break;
            case 'schema_check_error':
                $message = 'Check '.Values::quote((string) $check).' of schema '.$name.' threw or rejected, so the value it checks fails closed.';
                break;
            case 'schema_keyword_unsupported':
                if ($construct !== null) {
                    $message = 'Schema '.$name.' has conditions with '.$construct.', which this release of the SDK does not read, so the values they apply to fail closed rather than pass a rule that would refuse them. Upgrade the SDK, or keep the conditions out of what this application\'s target delivers.';
                    break;
                }
                $message = 'Schema '.$name.' uses '.($format !== null ? 'format '.Values::quote((string) $format) : 'keyword '.Values::quote((string) $keyword))
                    .', which this release of Featurevisor\\Schemas does not read, so the values it applies to fail closed. Upgrade the package, or keep the keyword out of what this application\'s target delivers.';
                break;
            case 'schema_read_missing':
                $message = 'Keyword '.$keyword.' of schema '.$name.' reads '.$read.', which has no value, so the values it applies to fail closed. Give it one, or say what the keyword does without it with ifMissing.';
                break;
            case 'schema_read_invalid':
                $message = 'Keyword '.$keyword.' of schema '.$name.' reads '.$read.', whose value it cannot use, so the values it applies to fail closed.';
                break;
            default:
                $message = 'Schema '.$name.' fails the value closed, since its references nest more than '.Engine::MAX_REFERENCE_DEPTH.' deep in the value, or come back to it at the same value.';
        }
        if ($pattern !== null) {
            $details = ['pattern' => $pattern];
        } elseif ($check !== null) {
            $details = ['schemaKey' => $schema, 'check' => $check, 'path' => $failure['path'] ?? ''];
        } elseif ($keyword !== null) {
            $details = ['schemaKey' => $schema, 'keyword' => $keyword] + ($format !== null ? ['format' => $format] : []) + ($read !== null ? ['read' => $read] : []) + ($construct !== null ? ['construct' => $construct] : []);
        } else {
            $details = ['schemaKey' => $schema];
        }
        $diagnostic = ['level' => 'error', 'code' => $code, 'message' => $message, 'details' => $details];
        if (($failure['error'] ?? null) !== null) $diagnostic['originalError'] = $failure['error'];
        ($this->api['reportDiagnostic'])($diagnostic);
    }

    /**
     * The first construct in conditions the SDK does not know, where the SDK can say, which fails a node closed. An SDK
     * from before it leaves such conditions to not match.
     *
     * @param mixed $conditions
     */
    public function unsupported($conditions): ?string
    {
        if (!isset($this->api['findUnsupportedCondition']) || $conditions === null) return null;
        return ($this->api['findUnsupportedCondition'])($conditions, ['readers' => ['input' => static fn() => null]]);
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
     * Follows a path from a node, through references, properties, array items and the values an open
     * object allows. It stops at oneOf, and gives null for a path the schema does not describe. In a
     * view, each node on the way, and each schema it references, has its matching mutations applied
     * for the value there.
     *
     * @param mixed $root
     * @param array<int, PathStep> $steps
     * @param array<int, string> $mpath Where the root sits in message paths, with the scopes around it.
     * @param array<int, Scope> $scopes
     */
    public static function locate(self $resolver, $root, array $steps, array $mpath = [], array $scopes = [], ?Walk $walk = null): ?Location
    {
        $absent = Values::absent();
        $node = $root;
        $value = $walk !== null ? $walk->value : $absent;
        $required = false;
        $dependentOn = null;
        $around = null;
        $excluded = false;
        $readOnly = false;
        $open = $walk === null || $walk->open;
        foreach ($steps as $index => $step) {
            $inView = $walk !== null && $index >= $walk->start;
            $adjust = $inView ? $walk->adjust : null;
            $required = false;
            $dependentOn = null;
            // The node's messages, then those of each schema it references, at the same depth.
            $seen = [];
            // A nullable branch can lead back to the node it is in, which no path goes through.
            $passed = [];
            $resolved = $adjust !== null ? $adjust($node, $value) : $node;
            // An object that is read only makes every field inside it read only, as `excluded` reaches them.
            $readOnly = $readOnly || Values::get(Engine::annotationsOf($node, $resolver), 'readOnly') === true || Values::get(Values::get($resolved, 'annotations'), 'readOnly') === true;
            while (true) {
                // Variants of variants are new objects each time, so the count stops them too.
                if (!$resolved instanceof \stdClass || in_array($resolved, $passed, true) || count($passed) > Engine::MAX_REFERENCE_DEPTH) return null;
                $passed[] = $resolved;
                $messages = Values::get($resolved, 'messages');
                if ($messages instanceof \stdClass) $scopes[] = new Scope($messages, count($mpath));
                $key = Values::get($resolved, 'schema');
                $variant = is_string($key) ? null : Variants::variantFor($resolved, $value, $resolver);
                if ($variant !== null && $step->kind === PathStep::KEY && !self::hasField($variant, (string) $step->key)) {
                    $other = Variants::variantWith($resolved, (string) $step->key, $resolver);
                    // In a view, a field of a variant the value does not say it is does not apply.
                    if ($other !== null && self::hasField($other, (string) $step->key)) {
                        $variant = $other;
                        $excluded = $excluded || ($inView && !$open);
                    }
                }
                // An object that can be null has the fields of its other branch.
                $inner = $variant ?? (is_string($key) ? null : Derived::nullableOf($resolved, $resolver));
                if ($inner !== null) {
                    $resolved = $adjust !== null ? $adjust($inner, $value) : $inner;
                    continue;
                }
                if (Values::isList(Values::get($resolved, 'oneOf'))) return null;
                if (!is_string($key)) break;
                if (in_array($key, $seen, true)) return null;
                $seen[] = $key;
                $target = Engine::referenceOf($resolved, $resolver);
                $resolved = $adjust !== null ? $adjust($target, $value) : $target;
            }

            if ($step->kind === PathStep::KEY) {
                $name = (string) $step->key;
                $properties = Values::get($resolved, 'properties');
                // A key the object requires is required whatever properties holds.
                $listed = Values::get($resolved, 'required');
                $required = Values::isList($listed) && in_array($name, $listed, true);
                if (!$required && Values::get($resolved, 'dependentRequired') instanceof \stdClass) {
                    $keys = Engine::requiredKeys($resolved, $value);
                    $required = array_key_exists($name, $keys);
                    $dependentOn = $keys[$name] ?? null;
                }
                if (Values::has($properties, $name)) {
                    $node = $properties->{$name};
                    // A view that starts at a field has no input for what is around it, so only what is inside it can say
                    // the field does not apply, and it is judged rather than let through.
                    $excluded = $excluded || (Values::get($node, 'excluded') === true && ($walk === null || $index >= $walk->start));
                    $mpath[] = $name;
                } elseif (($values = self::valuesNode($resolved)) !== null) {
                    $node = $values;
                    $mpath[] = '*';
                } else {
                    return null;
                }
                if ($inView) {
                    $around = $value;
                    $value = Values::child($value, $name);
                }
            } elseif ($step->kind === PathStep::VALUES) {
                $values = self::valuesNode($resolved);
                if ($values === null) return null;
                $node = $values;
                $mpath[] = '*';
                // * names no one value.
                $open = true;
                if ($inView) {
                    $around = $value;
                    $value = $absent;
                }
            } else {
                // An index or []: every item of an array is described alike.
                if (Values::get($resolved, 'type') !== 'array') return null;
                $node = Values::has($resolved, 'items') ? $resolved->items : self::stringItems();
                $mpath[] = '[]';
                $open = $open || $step->kind === PathStep::ITEMS;
                if ($inView) $value = $step->kind === PathStep::INDEX && is_array($value) && Values::isList($value) ? ($value[$step->index] ?? $absent) : $absent;
            }
        }
        $location = new Location($node, $mpath, $scopes, $value, $required, $dependentOn, $around, $excluded, $open);
        $location->readOnly = $readOnly;
        return $location;
    }

    /** Whether an object lists a field. */
    private static function hasField(\stdClass $node, string $key): bool
    {
        return Values::has(Values::get($node, 'properties'), $key);
    }

    /** The value of an open object that allows any value, `additionalProperties: true`, which no rule judges. */
    private static ?\stdClass $anyValue = null;

    private static function anyValue(): \stdClass
    {
        return self::$anyValue ??= new \stdClass();
    }

    /**
     * The node of an open object's values: its `additionalProperties` schema, or any value where it is `true`, though
     * not in variants no value has chosen, whose `true` only says nobody can tell an extra key yet.
     */
    private static function valuesNode(\stdClass $node): ?\stdClass
    {
        $additional = Values::get($node, 'additionalProperties');
        if ($additional instanceof \stdClass) return $additional;
        return $additional === true && !Variants::isUnchosen($node) ? self::anyValue() : null;
    }

    private static function stringItems(): \stdClass
    {
        return self::$stringItems ??= (object) ['type' => 'string'];
    }

    /**
     * A path's steps with `*` for each key an open object does not list, as the paths of what rules read name one. A
     * path the schema does not describe is as it was.
     *
     * @param array<int, PathStep> $steps
     * @param mixed $root
     * @return array<int, PathStep>
     */
    public static function withOpenKeys(array $steps, $root, self $resolver): array
    {
        $found = self::locate($resolver, $root, $steps);
        if ($found === null) return $steps;
        foreach ($found->mpath as $at => $name) {
            if ($name === '*' && $steps[$at]->kind === PathStep::KEY && $steps[$at]->key !== '*') $steps[$at] = new PathStep(PathStep::VALUES);
        }
        return $steps;
    }
}
