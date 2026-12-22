<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * What a handle's members describe: rules with every matching mutation applied at every depth, the
 * fields a form's rules read, what to validate again when one changes, and what a form has yet to fill.
 *
 * @internal
 */
final class Views
{
    /**
     * The schemas a node of a view came through, whose references resolveTree put it in place of.
     *
     * @var \WeakMap<\stdClass, array<int, string>>|null
     */
    private static ?\WeakMap $inlined = null;

    /**
     * Applies a node's mutations whose conditions match the value at it, in the schema's package
     * evaluation. A node whose mutations cannot be applied stays as it is, since a view describes a
     * form and validating reports the failure. In a validation, failClosed, a condition that fails is
     * thrown on instead, so the walk stops: the value fails closed, and nothing words issues the
     * caller never gets.
     */
    public static function adjuster(Closure $match, bool $failClosed = false, ?Run $run = null): Closure
    {
        return static function ($node, $value) use ($match, $failClosed, $run) {
            if (!Engine::hasMutations($node)) return $node;
            try {
                $matched = Engine::matchingMutations($node->mutations, $value, $match, $run, $node);
            } catch (\Throwable $error) {
                if ($failClosed) throw $error;
                return $node;
            }
            try {
                return Engine::mutatedRules($node, $matched);
            } catch (\Throwable $error) {
                return $node;
            }
        };
    }

    /**
     * An adjuster that asks once for each node and value. Every field of a form walks from the schema's
     * root, so without it each would match all the root's mutations again. `$known` is what a view's
     * handles share, until the datafile or the context changes.
     */
    public static function adjustOnce(Closure $adjust, \WeakMap $known): Closure
    {
        return static function ($node, $value) use ($adjust, $known) {
            if (!$node instanceof \stdClass || !Values::has($node, 'mutations')) return $node;
            $key = self::valueKey($value);
            // Held as an object, since an array would be copied whole for each value a list's rows bring.
            $byValue = $known[$node] ?? null;
            if ($byValue === null) $known[$node] = $byValue = new \ArrayObject();
            if (!isset($byValue[$key])) {
                // The value is kept with its answer, so the id that names it stays its own.
                $byValue[$key] = [$value, $adjust($node, $value)];
            }
            return $byValue[$key][1];
        };
    }

    /** What names a value among others: an object by itself, any other value by what it is. */
    private static function valueKey($value): string
    {
        if (is_object($value)) return 'o'.spl_object_id($value);
        if (is_array($value)) return Values::arrayKey($value);
        return gettype($value).':'.(is_float($value) && is_nan($value) ? 'nan' : var_export($value, true));
    }

    /** Applies the mutations that always apply, for what describes a schema without an input. */
    public static function always(): Closure
    {
        static $always = null;
        return $always ??= self::adjuster(static fn($conditions): bool => $conditions === '*');
    }

    /** Whether conditions read the value at their node, through `input` or a `valueFrom` that reads it. @param mixed $conditions */
    public static function readsInputCondition($conditions): bool
    {
        $found = false;
        Engine::inputsOf($conditions, static function (string $path) use (&$found): void {
            $found = true;
        });
        return $found;
    }

    /**
     * A matcher for what describes a schema without an input: conditions that read the input do not match, and those
     * that read only the context, or nothing, as `*`, are answered.
     */
    public static function contextOnly(Closure $match): Closure
    {
        return static fn($conditions, $readers): bool => !self::readsInputCondition($conditions) && $match($conditions, $readers);
    }

    /** Whether a schema has mutations, at any depth and through references, whose conditions read the context alone. @param mixed $node */
    public static function contextMutates($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static function (\stdClass $each): bool {
            $mutations = $each->mutations ?? null;
            if (!is_array($mutations)) return false;
            foreach ($mutations as $mutation) {
                if ($mutation instanceof \stdClass && ($mutation->conditions ?? null) !== '*' && !self::readsInputCondition($mutation->conditions ?? null)) return true;
            }
            return false;
        });
    }

    /** Whether a schema has mutations or variants at any depth, through references too, so how its form data reads depends on what was read. */
    public static function readsFormAgain($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static fn(\stdClass $each): bool => Engine::hasMutations($each) || Variants::of($each, $resolver) !== null);
    }

    /**
     * The parts of a source that read outside the value: an attribute or a variable, and a lookup's table and key.
     *
     * @param mixed $source
     * @param array<int, \stdClass> $into
     */
    private static function outsideSources($source, array &$into): void
    {
        if (!$source instanceof \stdClass || is_string($source->input ?? null)) return;
        $lookup = $source->lookup ?? null;
        if ($lookup instanceof \stdClass) {
            if (!(($lookup->table ?? null) instanceof \stdClass)) self::outsideSources($lookup, $into);
            self::outsideSources($source->key ?? null, $into);
            return;
        }
        $into[] = $source;
    }

    /**
     * The leaves of conditions that read outside the value, each alone, and the sources compared with it.
     *
     * @param mixed $conditions
     * @param array{conditions: array<int, mixed>, sources: array<int, \stdClass>} $reads
     */
    private static function outsideLeaves($conditions, array &$reads, int $depth = 0): void
    {
        if ($depth > Engine::MAX_REFERENCE_DEPTH) return;
        $tree = $conditions;
        if (is_string($tree) && preg_match('/\A\s*[{\[]/', $tree) === 1) {
            $tree = json_decode($tree);
            if ($tree === null) return;
        }
        if (is_array($tree)) {
            foreach ($tree as $each) self::outsideLeaves($each, $reads, $depth + 1);
            return;
        }
        if (is_string($tree)) {
            if ($tree !== '*') $reads['conditions'][] = $tree;
            return;
        }
        if (!$tree instanceof \stdClass) return;
        $grouped = false;
        foreach (['and', 'or', 'not'] as $group) {
            if (property_exists($tree, $group)) {
                $grouped = true;
                self::outsideLeaves($tree->{$group}, $reads, $depth + 1);
            }
        }
        if ($grouped) return;
        $from = $tree->valueFrom ?? null;
        if (is_string($tree->input ?? null)) {
            // The value's own side is the input, so only the other side reads outside.
            self::outsideSources($from, $reads['sources']);
            return;
        }
        if ($from instanceof \stdClass && is_string($from->input ?? null)) {
            // Compared with a field, so what the leaf's own side reads is what can change.
            if (is_string($tree->attribute ?? null)) {
                $reads['sources'][] = (object) ['attribute' => $tree->attribute];
            } elseif (is_string($tree->variable ?? null)) {
                $reads['sources'][] = isset($tree->feature) ? (object) ['feature' => $tree->feature, 'variable' => $tree->variable, 'path' => $tree->path ?? null] : (object) ['variable' => $tree->variable, 'path' => $tree->path ?? null];
            }
            return;
        }
        $reads['conditions'][] = $tree;
    }

    /**
     * What a schema reads from outside its value, at any depth, through references and what its mutations write: the
     * leaves of its mutations' and issue entries' conditions, each alone, and every attribute, variable or table its
     * keywords, defaults and entries' params read. Answering them tells whether the same value could validate
     * otherwise, without the context itself.
     *
     * @param mixed $node
     * @return array{conditions: array<int, mixed>, sources: array<int, \stdClass>}
     */
    public static function outsideReadsOf($node, Store $resolver): array
    {
        $reads = ['conditions' => [], 'sources' => []];
        $seen = [];
        $collect = static function (\stdClass $each) use (&$reads, &$seen, $resolver, &$collect): bool {
            if (in_array($each, $seen, true)) return false;
            $seen[] = $each;
            foreach (Keywords::readKeywords($each) as $keyword) self::outsideSources($each->{$keyword}, $reads['sources']);
            if (Keywords::isDefaultRead($each)) self::outsideSources(Values::get(Values::get($each, 'annotations'), 'default'), $reads['sources']);
            foreach ([$each->mutations ?? null, $each->issues ?? null] as $list) {
                if (!is_array($list)) continue;
                foreach ($list as $entry) {
                    if (!$entry instanceof \stdClass) continue;
                    self::outsideLeaves($entry->conditions ?? null, $reads);
                    if (($entry->params ?? null) instanceof \stdClass) {
                        foreach (get_object_vars($entry->params) as $param) self::outsideSources($param, $reads['sources']);
                    }
                }
            }
            foreach (self::writesOf($each, $resolver) as $write) {
                $part = $write['written']['part'];
                if ($part instanceof \stdClass) self::someNode($part, $resolver, $collect);
            }
            return false;
        };
        self::someNode($node, $resolver, $collect);
        return $reads;
    }

    /** Whether a schema has `issues` entries at any depth, or a mutation that writes them, through references too. */
    public static function holdsEntries($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static function (\stdClass $each): bool {
            $issues = $each->issues ?? null;
            if (is_array($issues) && $issues !== []) return true;
            $mutations = $each->mutations ?? null;
            if (!is_array($mutations)) return false;
            foreach ($mutations as $mutation) {
                $operations = $mutation instanceof \stdClass ? ($mutation->operations ?? null) : null;
                if (!is_array($operations)) continue;
                foreach ($operations as $operation) {
                    $path = $operation instanceof \stdClass ? ($operation->path ?? null) : null;
                    if (is_array($path) && in_array('issues', $path, true)) return true;
                }
            }
            return false;
        });
    }

    /** Whether a schema has mutations that always apply, at any depth, which the build could not apply itself. */
    public static function alwaysChanges($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static function (\stdClass $each): bool {
            $mutations = Values::get($each, 'mutations');
            if (!Values::isList($mutations)) return false;
            foreach ($mutations as $mutation) {
                if ($mutation instanceof \stdClass && Values::get($mutation, 'conditions') === '*') return true;
            }
            return false;
        });
    }

    /**
     * A node's children: each property with its key, the items and an open object's values with `[]`
     * and `*`, and each `oneOf` branch with none.
     *
     * @return array<int, array{0: mixed, 1: string|null, 2: string|null}>
     */
    private static function childrenOf(\stdClass $node): array
    {
        $children = [];
        $properties = Values::get($node, 'properties');
        if ($properties instanceof \stdClass) {
            foreach (get_object_vars($properties) as $key => $child) $children[] = [$child, (string) $key, null];
        }
        if (Values::get($node, 'items') instanceof \stdClass) $children[] = [$node->items, null, '[]'];
        if (Values::get($node, 'additionalProperties') instanceof \stdClass) $children[] = [$node->additionalProperties, null, '*'];
        $branches = Values::get($node, 'oneOf');
        if (Values::isList($branches)) {
            foreach ($branches as $branch) $children[] = [$branch, null, null];
        }
        return $children;
    }

    /**
     * A node with each child mapped, as childrenOf lists them: a copy when a child maps to another, and the
     * node itself when every child maps to itself.
     */
    private static function mapChildren(\stdClass $node, Closure $map): \stdClass
    {
        $copy = null;
        $properties = $node->properties ?? null;
        if ($properties instanceof \stdClass) {
            $mapped = null;
            foreach (get_object_vars($properties) as $key => $child) {
                $found = $map($child, (string) $key, null);
                if ($mapped === null && $found !== $child) $mapped = clone $properties;
                if ($mapped !== null) $mapped->{(string) $key} = $found;
            }
            if ($mapped !== null) {
                $copy = clone $node;
                $copy->properties = $mapped;
            }
        }
        $items = $node->items ?? null;
        if ($items instanceof \stdClass) {
            $found = $map($items, null, '[]');
            if ($found !== $items) {
                $copy ??= clone $node;
                $copy->items = $found;
            }
        }
        $additional = $node->additionalProperties ?? null;
        if ($additional instanceof \stdClass) {
            $found = $map($additional, null, '*');
            if ($found !== $additional) {
                $copy ??= clone $node;
                $copy->additionalProperties = $found;
            }
        }
        $branches = $node->oneOf ?? null;
        if (is_array($branches) && Values::isList($branches)) {
            $mapped = [];
            $changed = false;
            foreach ($branches as $branch) {
                $found = $map($branch, null, null);
                $changed = $changed || $found !== $branch;
                $mapped[] = $found;
            }
            if ($changed) {
                $copy ??= clone $node;
                $copy->oneOf = $mapped;
            }
        }
        return $copy ?? $node;
    }

    /**
     * The keys of the schemas a node references, one through another and through a nullable one's
     * branch, in a view or outside one.
     *
     * @param mixed $node
     * @return array<int, string>
     */
    public static function referencesOf($node, Store $resolver): array
    {
        if (!$node instanceof \stdClass) return [];
        $branches = Values::get($node, 'oneOf');
        if (Values::isList($branches)) {
            $others = array_values(array_filter($branches, static fn($branch): bool => !(Values::has($branch, 'const') && $branch->const === null)));
            return count($others) === 1 ? self::referencesOf($others[0], $resolver) : [];
        }
        $keys = self::$inlined !== null && isset(self::$inlined[$node]) ? self::$inlined[$node] : [];
        for ($current = $node; $current instanceof \stdClass && is_string(Values::get($current, 'schema')) && !in_array($current->schema, $keys, true); $current = Engine::referenceOf($current, $resolver)) {
            $keys[] = $current->schema;
        }
        return $keys;
    }

    /**
     * A node's subtree for a value, with the matching mutations applied at every node for the value
     * there, and what its keywords read in their place. References are inlined, so each use of a
     * schema, such as a billing and a shipping address, resolves for its own value. Items and the
     * values of an open object resolve for no value, since each is its own, and keep every variant to
     * choose from, as a node does outside a view.
     *
     * @param mixed $node
     * @param mixed $value
     * @param array<int, string> $seen
     * @return mixed
     */
    public static function resolveTree($node, $value, Closure $adjust, Store $resolver, ?callable $read = null, $around = null, bool $open = false, array $seen = [])
    {
        $adjusted = $adjust($node, $value);
        if (!$adjusted instanceof \stdClass) return $adjusted;
        $current = $read !== null && (Keywords::readKeywords($adjusted) !== [] || Keywords::isDefaultRead($adjusted))
            ? Keywords::describeNode($adjusted, $read, $around)
            : $adjusted;
        $key = Values::get($current, 'schema');
        $variant = $open || is_string($key) ? null : Variants::variantFor($current, $value, $resolver);
        if ($variant !== null) return self::resolveTree($variant, $value, $adjust, $resolver, $read, $around, $open, $seen);
        if (!is_string($key)) {
            // What the value's own keys bring is required of it as any key is.
            if (Values::get($current, 'dependentRequired') instanceof \stdClass) {
                $current = Values::assign($current, (object) ['required' => array_map('strval', array_keys(Engine::requiredKeys($current, $value)))]);
            }
            return self::mapChildren($current, static function ($child, ?string $name, ?string $many) use ($value, $adjust, $resolver, $read, $around, $open, $seen) {
                return self::resolveTree(
                    $child,
                    $many !== null ? Values::absent() : ($name !== null ? Values::child($value, $name) : $value),
                    $adjust,
                    $resolver,
                    $read,
                    // A field's and an open value's is this object. An item's is the one around its list.
                    $name !== null || $many === '*' ? $value : $around,
                    $open || $many !== null,
                    $seen
                );
            });
        }
        $target = in_array($key, $seen, true) ? null : Engine::referenceOf($current, $resolver);
        if ($target === null) return $current;
        $inner = self::resolveTree($target, $value, $adjust, $resolver, $read, $around, $open, [...$seen, $key]);
        if (!$inner instanceof \stdClass) return $inner;
        // The reference's own annotations win over the referenced schema's, as they do outside a view.
        $found = Values::assign($inner, (object) ['annotations' => Values::assign(Values::get($inner, 'annotations'), Values::get($current, 'annotations'))]);
        self::$inlined ??= new \WeakMap();
        self::$inlined[$found] = [$key, ...(self::$inlined[$inner] ?? [])];
        return $found;
    }

    /** Whether a value a mutation writes holds a keyword that reads, at any depth. */
    private static function writesReads($value, int $depth = 0): bool
    {
        if ($depth > Engine::MAX_REFERENCE_DEPTH) return false;
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::writesReads($item, $depth + 1)) return true;
            }
            return false;
        }
        if (!$value instanceof \stdClass) return false;
        if (Keywords::readKeywords($value) !== [] || Keywords::isDefaultRead($value)) return true;
        foreach (get_object_vars($value) as $item) {
            if (self::writesReads($item, $depth + 1)) return true;
        }
        return false;
    }

    /** Whether a mutation's operation can leave a keyword that reads: one it writes, or one in a node it writes. */
    private static function operationReads($operation): bool
    {
        if (!$operation instanceof \stdClass) return false;
        $path = Values::get($operation, 'path');
        $value = Values::get($operation, 'value');
        $last = Values::isList($path) && $path !== [] ? $path[count($path) - 1] : null;
        return self::writesReads($value)
            || ($value instanceof \stdClass && (in_array($last, Keywords::READ, true) || $last === 'default'))
            || ($last === 'annotations' && $value instanceof \stdClass && Keywords::isDefaultRead((object) ['annotations' => $value]));
    }

    /**
     * Whether a test holds for a node or any under it, at any depth and through references.
     *
     * @param mixed $node
     * @param array<int, string> $seen
     */
    public static function someNode($node, Store $resolver, Closure $test, array &$seen = []): bool
    {
        if (!$node instanceof \stdClass) return false;
        if ($test($node)) return true;
        $key = Values::get($node, 'schema');
        if (is_string($key) && !in_array($key, $seen, true)) {
            $seen[] = $key;
            if (self::someNode(Engine::referenceOf($node, $resolver), $resolver, $test, $seen)) return true;
        }
        foreach (self::childrenOf($node) as [$child]) {
            if (self::someNode($child, $resolver, $test, $seen)) return true;
        }
        return false;
    }

    /** Whether a node's own keywords or `default` are read, or can be once one of its mutations matches. */
    private static function holdsReads(\stdClass $node): bool
    {
        if (Keywords::readKeywords($node) !== [] || Keywords::isDefaultRead($node)) return true;
        $mutations = Values::get($node, 'mutations');
        if (!Values::isList($mutations)) return false;
        foreach ($mutations as $mutation) {
            $operations = Values::get($mutation, 'operations');
            if (!Values::isList($operations)) continue;
            foreach ($operations as $operation) {
                if (self::operationReads($operation)) return true;
            }
        }
        return false;
    }

    /**
     * Whether nothing under a node, through references, has mutations or variants or reads a keyword, so
     * what describes it is the same whatever the values and the context.
     *
     * @param mixed $node
     */
    public static function isStatic($node, Store $resolver): bool
    {
        return !self::someNode($node, $resolver, static fn(\stdClass $each): bool => Engine::hasMutations($each)
            || Variants::of($each, $resolver) !== null || self::holdsReads($each));
    }

    /**
     * Whether any keyword of a node, at any depth and through references, or any `default` beside them,
     * is read rather than written, or can be once a mutation matches, so what describes the node
     * depends on the context.
     *
     * @param mixed $node
     */
    public static function readsValues($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static fn(\stdClass $each): bool => self::holdsReads($each));
    }

    /**
     * Whether a node's answers follow the context, at any depth and through references: through what
     * its keywords read, or through a condition of its mutations or issues that reads more than the
     * value validated.
     *
     * @param mixed $node
     */
    public static function followsContext($node, Store $resolver): bool
    {
        return self::someNode($node, $resolver, static function (\stdClass $each): bool {
            if (self::holdsReads($each)) return true;
            foreach (['mutations', 'issues'] as $list) {
                $entries = Values::get($each, $list);
                if (!Values::isList($entries)) continue;
                foreach ($entries as $entry) {
                    if ($entry instanceof \stdClass && Engine::readsOutside(Values::get($entry, 'conditions'))) return true;
                }
            }
            return false;
        });
    }

    /**
     * A copy of values with a value at a path, so the fields around it read as they will. `[]` and `*` name no one place.
     *
     * @param mixed $values
     * @param array<int, PathStep> $steps
     * @param mixed $value
     * @return mixed
     */
    public static function place($values, array $steps, $value)
    {
        return self::placeable($values, $steps) ? self::put($values, $steps, 0, $value) : $values;
    }

    /**
     * Values with a value at the path's steps from one on: the values themselves where they hold it
     * already, as they do for every field of a form but the one that changes, or a copy.
     *
     * @param mixed $values
     * @param array<int, PathStep> $steps
     * @param mixed $value
     * @return mixed
     */
    private static function put($values, array $steps, int $at, $value)
    {
        if ($at === count($steps)) return $value;
        $step = $steps[$at];
        if ($step->kind === PathStep::KEY) {
            $key = (string) $step->key;
            $held = Values::child($values, $key);
            $placed = self::put($held, $steps, $at + 1, $value);
            if ($placed === $held && $values instanceof \stdClass) return $values;
            $copy = Values::assign($values);
            $copy->{$key} = $placed;
            return $copy;
        }
        if ($step->kind === PathStep::INDEX) {
            $list = is_array($values) && Values::isList($values) ? $values : [];
            $index = (int) $step->index;
            $held = $list[$index] ?? Values::absent();
            $placed = self::put($held, $steps, $at + 1, $value);
            if ($index < count($list) && $placed === $list[$index]) return $values;
            for ($fill = count($list); $fill < $index; $fill++) $list[] = null;
            $list[$index] = $placed;
            return $list;
        }
        return $values;
    }

    /** How far past the end of a list a value can be placed, so an index from a request costs nothing in time or memory. */
    public const PLACE_BEYOND = 1024;

    /**
     * Whether the value a path names can be placed in a view's values: it is not too long, no key is one PHP cannot
     * write and no index goes past a list's length by more than PLACE_BEYOND. A value for any other is validated on
     * its own.
     *
     * @param mixed $values
     * @param array<int, PathStep> $steps
     */
    public static function placeable($values, array $steps): bool
    {
        if (count($steps) > Paths::MAX_STEPS) return false;
        foreach ($steps as $step) {
            if ($step->kind === PathStep::KEY) {
                // No value holds such a key, since PHP refuses a property that starts with NUL.
                if ($step->key !== '' && $step->key[0] === "\0") return false;
                $values = Values::child($values, (string) $step->key);
            } elseif ($step->kind === PathStep::INDEX) {
                $list = is_array($values) && Values::isList($values) ? $values : [];
                if ((int) $step->index > count($list) + self::PLACE_BEYOND) return false;
                $values = $list[(int) $step->index] ?? Values::absent();
            } else {
                return true;
            }
        }
        return true;
    }

    /**
     * A dot path, as conditions and entries write the fields they read, from a node's path, written as `field` takes
     * paths, a key quoted where a path would read it otherwise.
     */
    private static function joinDots(string $at, string $path): string
    {
        if ($path === '') return $at;
        foreach (explode('.', $path) as $key) $at = Paths::joinKey($at, $key);
        return $at;
    }

    /** The path of a node's child, as childrenOf names it: a key, its items or its values, or a branch at its own. */
    private static function childPath(string $at, ?string $name, ?string $many): string
    {
        return $name !== null ? Paths::joinKey($at, $name) : ($many === '[]' ? $at.'[]' : ($many !== null ? Paths::joinPaths($at, '*') : $at));
    }

    /** A path relative to a node, which may be the node's own or start at its items, joined to the node's. */
    private static function placed(string $at, string $path): string
    {
        if ($path === '') return $at;
        return Paths::joinPaths($at, $path);
    }

    /**
     * The fields, relative to a node, that its rules read beside the one they judge: those the
     * conditions of its mutations and issues name, those that bring others through `dependentRequired`,
     * and those a keyword looks up its value by, at any depth and through references, as `field` takes
     * paths: `accountType`, `address.country` or `items[].room`.
     *
     * @param mixed $node
     * @return array<int, string>
     */
    public static function readsOf($node, Store $resolver): array
    {
        $reads = [];
        $add = static function (string $read) use (&$reads): void {
            if (!in_array($read, $reads, true)) $reads[] = $read;
        };
        $visit = static function ($current, string $at, array $seen, ?string $owner) use (&$visit, $add, $resolver): void {
            if (!$current instanceof \stdClass) return;
            // A lookup's key is a field beside this one, which nothing names from the field itself.
            if ($owner !== null) {
                foreach (Keywords::readKeywords($current) as $keyword) {
                    Keywords::inputsOfSource($current->{$keyword}, static function (string $path) use ($add, $owner): void {
                        $add(self::joinDots($owner, $path));
                    });
                }
            }
            foreach (['mutations', 'issues'] as $list) {
                $entries = Values::get($current, $list);
                if (!Values::isList($entries)) continue;
                foreach ($entries as $entry) {
                    Engine::inputsOf($entry instanceof \stdClass ? Values::get($entry, 'conditions') : null, static function (string $path) use ($add, $at): void {
                        $add(self::joinDots($at, $path));
                    });
                }
            }
            // What a mutation writes reads once it matches, as what the node holds does.
            foreach (self::writesOf($current, $resolver) as $write) {
                $written = $write['written'];
                $visit($written['part'], self::placed($at, $written['at']), $seen, self::ownerOf($at, $written, $owner));
            }
            // What tells variants apart is read, to know which fields there are.
            $variants = Variants::of($current, $resolver);
            if ($variants !== null) $add(Paths::joinKey($at, $variants['key']));
            // A key that brings others is read, to know whether they are required.
            $dependent = Values::get($current, 'dependentRequired');
            if ($dependent instanceof \stdClass) {
                foreach (Values::keys($dependent) as $trigger) $add(Paths::joinKey($at, $trigger));
            }
            $key = Values::get($current, 'schema');
            if (is_string($key) && !in_array($key, $seen, true)) $visit(Engine::referenceOf($current, $resolver), $at, [...$seen, $key], $owner);
            foreach (self::childrenOf($current) as [$child, $name, $many]) {
                $visit(
                    $child,
                    self::childPath($at, $name, $many),
                    $seen,
                    $name !== null || $many === '*' ? $at : $owner
                );
            }
        };
        $visit($node, '', [], null);
        return $reads;
    }

    /**
     * Follows an operation's path through `properties`, `items` and references to the field it writes into.
     *
     * @return array{at: string, owner: string|null, before: mixed, rest: array<int, mixed>, part: mixed, past: array<int, array{at: string, node: \stdClass}>}
     */
    private static function writtenBy(\stdClass $operation, \stdClass $node, Store $resolver): array
    {
        $path = $operation->path;
        $at = '';
        $owner = null;
        $before = $node;
        $index = 0;
        $past = [];
        while ($index < count($path)) {
            $next = $path[$index + 1] ?? null;
            $passed = [];
            for ($each = $before; $each instanceof \stdClass && is_string(Values::get($each, 'schema'));) {
                $each = Engine::referenceOf($each, $resolver);
                if (!$each instanceof \stdClass || in_array($each, $passed, true)) break;
                $passed[] = $each;
                $past[] = ['at' => $at, 'node' => $each];
            }
            $before = Engine::followNode($before, $resolver);
            if ($path[$index] === 'properties' && is_string($next)) {
                $owner = $at;
                $at = Paths::joinKey($at, $next);
                $before = Values::get(Values::get($before, 'properties'), $next);
                $index += 2;
            } elseif ($path[$index] === 'items') {
                $at .= '[]';
                $before = Values::get($before, 'items');
                $index += 1;
            } elseif ($path[$index] === 'oneOf' && is_int($next)) {
                // A branch's fields sit where the node's do.
                $branches = Values::get($before, 'oneOf');
                $before = Values::isList($branches) ? ($branches[$next] ?? null) : null;
                $index += 2;
            } else {
                break;
            }
        }
        $rest = array_slice($path, $index);
        $part = Values::get($operation, 'value');
        for ($step = count($rest) - 1; $step >= 0; $step--) {
            $key = $rest[$step];
            $part = is_string($key) ? (object) [$key => $part] : [$part];
        }
        return ['at' => $at, 'owner' => $owner, 'before' => $before, 'rest' => $rest, 'part' => $part, 'past' => $past];
    }

    /**
     * Every operation of a node's mutations, with its mutation and what it writes.
     *
     * @return array<int, array{mutation: \stdClass, operation: \stdClass, written: array<string, mixed>}>
     */
    public static function writesOf(\stdClass $node, Store $resolver): array
    {
        $writes = [];
        $mutations = Values::get($node, 'mutations');
        if (!Values::isList($mutations)) return $writes;
        foreach ($mutations as $mutation) {
            $operations = Values::get($mutation, 'operations');
            if (!$mutation instanceof \stdClass || !Values::isList($operations)) continue;
            foreach ($operations as $operation) {
                if ($operation instanceof \stdClass && Values::isList(Values::get($operation, 'path'))) {
                    $writes[] = ['mutation' => $mutation, 'operation' => $operation, 'written' => self::writtenBy($operation, $node, $resolver)];
                }
            }
        }
        return $writes;
    }

    /** The object around the field an operation writes into, whose fields a lookup there reads. */
    private static function ownerOf(string $at, array $written, ?string $owner): ?string
    {
        return $written['owner'] === null ? $owner : self::placed($at, $written['owner']);
    }

    /**
     * The names a value lists, a string, strings, or the lists of a map, for a change to what is required.
     *
     * @param mixed $value
     * @param array<int, string> $into
     */
    private static function namesIn($value, array &$into, int $depth = 0): void
    {
        if (is_string($value)) {
            if (!in_array($value, $into, true)) $into[] = $value;
        } elseif ($depth > Engine::MAX_REFERENCE_DEPTH) {
            return;
        } elseif (is_array($value)) {
            foreach ($value as $item) self::namesIn($item, $into, $depth + 1);
        } elseif ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $item) self::namesIn($item, $into, $depth + 1);
        }
    }

    /**
     * The fields, relative to a node, that one of its mutation's operations changes: the field it writes
     * into, or for a change to what that object requires, every field it names. One that sets or removes
     * a whole list changes every field the list can hold too, whether the node, another mutation or a
     * schema it reaches into put it there. A change to `messages` changes no rule.
     *
     * @param array<string, mixed> $written
     * @return array<int, string>
     */
    private static function changedFields(\stdClass $operation, array $written, Closure $listed, Store $resolver): array
    {
        $keyword = $written['rest'][0] ?? null;
        $at = $written['at'];
        if ($keyword === 'required' || $keyword === 'dependentRequired') {
            $names = [];
            self::namesIn(Values::get($operation, 'value'), $names);
            $op = Values::get($operation, 'op');
            if ($op === 'set' || $op === 'remove') {
                self::namesIn(Values::get($written['before'], $keyword), $names);
                foreach ($listed($at, $keyword) as $other) self::namesIn($other, $names);
                // A change to one use of a schema comes after the schema's own, so it undoes those too.
                foreach ($written['past'] as $past) {
                    foreach (self::writesOf($past['node'], $resolver) as $write) {
                        if (self::placed($past['at'], $write['written']['at']) === $at && ($write['written']['rest'][0] ?? null) === $keyword) {
                            self::namesIn(Values::get($write['operation'], 'value'), $names);
                        }
                    }
                }
            }
            return array_map(static fn(string $name): string => Paths::joinKey($at, $name), $names);
        }
        return $at !== '' ? [$at] : [];
    }

    /**
     * Which fields, relative to a node, to validate again when another changes: for each field the
     * conditions of a mutation or an issue entry read, at any depth and through references, the fields
     * that mutation changes and the field that entry reports at, whether its conditions match now or
     * not, as `readsOf` writes paths. An entry's `params` read too, since its message words what they
     * read. An entry also waits while a field it reads is malformed, so what can change that field's
     * rules changes the entry's answer, and any rule reads an excluded field as absent.
     *
     * @param mixed $node
     * @return array<string, array<int, string>>
     */
    public static function dependentsOf($node, Store $resolver): array
    {
        $index = [];
        $entries = [];
        // The fields whose exclusion a field decides, by that field.
        $hides = [];
        // The places whose `required` a mutation writes, and those it writes whole, which can change what an object always requires.
        $rewritten = [];
        // Targets are the keys of a set for each read, in the order found. PHP makes a key such as `-5` a number.
        $add = static function (string $read, string $target) use (&$index): void {
            if ($target === '' || $target === $read) return;
            $index[$read][$target] = true;
        };
        $visit = static function ($current, string $at, array $seen, ?string $owner) use (&$visit, $add, &$entries, &$hides, &$rewritten, $resolver): void {
            if (!$current instanceof \stdClass) return;
            if ($owner !== null) {
                foreach (Keywords::readKeywords($current) as $keyword) {
                    Keywords::inputsOfSource($current->{$keyword}, static function (string $path) use ($add, $owner, $at): void {
                        $add(self::joinDots($owner, $path), $at);
                    });
                }
            }
            $writes = self::writesOf($current, $resolver);
            $listed = static function (string $field, string $keyword) use ($writes): array {
                $values = [];
                foreach ($writes as $write) {
                    if ($write['written']['at'] === $field && ($write['written']['rest'][0] ?? null) === $keyword) $values[] = Values::get($write['operation'], 'value');
                }
                return $values;
            };
            foreach ($writes as $write) {
                $written = $write['written'];
                $fields = self::changedFields($write['operation'], $written, $listed, $resolver);
                // A field written whole is excluded, or not, as what is written says.
                $excludes = $written['rest'] === [] || Values::has($written['part'], 'excluded');
                if ($written['rest'] === [] || $written['rest'][0] === 'required') $rewritten[] = self::placed($at, $written['at']);
                Engine::inputsOf(Values::get($write['mutation'], 'conditions'), static function (string $path) use ($fields, $add, $at, $excludes, &$hides): void {
                    foreach ($fields as $field) {
                        $add(self::joinDots($at, $path), self::placed($at, $field));
                        if ($excludes) $hides[] = ['by' => self::joinDots($at, $path), 'field' => self::placed($at, $field)];
                    }
                });
                // What it writes reads once the mutation matches, as what the node holds does.
                $visit($written['part'], self::placed($at, $written['at']), $seen, self::ownerOf($at, $written, $owner));
            }
            $issues = Values::get($current, 'issues');
            if (Values::isList($issues)) {
                foreach ($issues as $entry) {
                    if (!$entry instanceof \stdClass) continue;
                    $path = Values::get($entry, 'path');
                    $target = is_string($path) ? self::joinDots($at, $path) : $at;
                    $reads = [];
                    Engine::inputsOf(Values::get($entry, 'conditions'), static function (string $read) use (&$reads, $at): void {
                        $reads[] = self::joinDots($at, $read);
                    });
                    $params = Values::get($entry, 'params');
                    if ($params instanceof \stdClass) {
                        foreach (get_object_vars($params) as $param) {
                            Keywords::inputsOfSource($param, static function (string $read) use (&$reads, $at): void {
                                $reads[] = self::joinDots($at, $read);
                            });
                        }
                    }
                    $entries[] = ['reads' => $reads, 'target' => $target];
                }
            }
            // Choosing another variant takes away the fields of the one before.
            $variants = Variants::of($current, $resolver);
            if ($variants !== null) {
                $by = Paths::joinKey($at, $variants['key']);
                foreach ($variants['branches'] as $branch) {
                    foreach (Values::keys(Values::get($branch['node'], 'properties')) as $name) {
                        $add($by, Paths::joinKey($at, $name));
                        if ($name !== $variants['key']) $hides[] = ['by' => $by, 'field' => Paths::joinKey($at, $name)];
                    }
                }
            }
            $dependent = Values::get($current, 'dependentRequired');
            if ($dependent instanceof \stdClass) {
                foreach (get_object_vars($dependent) as $trigger => $brings) {
                    $names = [];
                    self::namesIn($brings, $names);
                    foreach ($names as $name) $add(Paths::joinKey($at, (string) $trigger), Paths::joinKey($at, $name));
                }
            }
            $key = Values::get($current, 'schema');
            if (is_string($key) && !in_array($key, $seen, true)) $visit(Engine::referenceOf($current, $resolver), $at, [...$seen, $key], $owner);
            foreach (self::childrenOf($current) as [$child, $name, $many]) {
                $visit(
                    $child,
                    self::childPath($at, $name, $many),
                    $seen,
                    $name !== null || $many === '*' ? $at : $owner
                );
            }
        };
        $visit($node, '', [], null);
        // An optional object left with no values once read is not there, so each field inside one decides whether its
        // own fields are asked for, at every depth.
        $holdsObject = static function ($field) use ($resolver): bool {
            $target = $field instanceof \stdClass && is_string(Values::get($field, 'schema')) ? Engine::referenceOf($field, $resolver) : $field;
            return $target instanceof \stdClass && (Values::get($target, 'type') === 'object' || Values::get($target, 'properties') instanceof \stdClass || Values::isList(Values::get($target, 'oneOf')));
        };
        $ownFields = static function ($current, array $seen, array $found = []) use (&$ownFields, $resolver): array {
            if (!$current instanceof \stdClass) return $found;
            $key = Values::get($current, 'schema');
            if (is_string($key)) return in_array($key, $seen, true) ? $found : $ownFields(Engine::referenceOf($current, $resolver), [...$seen, $key], $found);
            $properties = Values::get($current, 'properties');
            if ($properties instanceof \stdClass) {
                foreach (Values::keys($properties) as $name) $found[$name] = true;
            }
            $branches = Values::get($current, 'oneOf');
            if (Values::isList($branches)) {
                foreach ($branches as $branch) $found = $ownFields($branch, $seen, $found);
            }
            return $found;
        };
        $pathOf = static fn(string $at, ?string $name, ?string $many): string => self::childPath($at, $name, $many);
        $inside = static function ($current, string $at, array $seen, array &$found) use (&$inside, $pathOf, $resolver): void {
            if (!$current instanceof \stdClass) return;
            $key = Values::get($current, 'schema');
            if (is_string($key)) {
                if (!in_array($key, $seen, true)) $inside(Engine::referenceOf($current, $resolver), $at, [...$seen, $key], $found);
                return;
            }
            foreach (self::childrenOf($current) as [$child, $name, $many]) {
                $path = $pathOf($at, $name, $many);
                if ($name !== null || $many !== null) $found[$path] = true;
                $inside($child, $path, $seen, $found);
            }
        };
        $optionals = static function ($current, string $at, array $seen) use (&$optionals, $holdsObject, $ownFields, $inside, $pathOf, $add, $rewritten, $resolver): void {
            if (!$current instanceof \stdClass) return;
            $key = Values::get($current, 'schema');
            if (is_string($key)) {
                if (!in_array($key, $seen, true)) $optionals(Engine::referenceOf($current, $resolver), $at, [...$seen, $key]);
                return;
            }
            foreach (self::childrenOf($current) as [$child, $name, $many]) {
                $path = $pathOf($at, $name, $many);
                // An object the parent always requires is there whatever its fields hold, so they decide nothing about
                // it, unless a mutation can change what the parent requires.
                $required = Values::get($current, 'required');
                $always = Values::isList($required) && in_array($name, $required, true)
                    && !in_array($at, $rewritten, true) && !Derived::takesNull($child, $resolver);
                if ($name !== null && !$always && $holdsObject($child)) {
                    $fields = [];
                    foreach (array_keys($ownFields($child, $seen)) as $field) $fields[] = Paths::joinKey($path, (string) $field);
                    $found = [];
                    $inside($child, $path, $seen, $found);
                    foreach (array_keys($found) as $read) {
                        foreach ($fields as $field) $add((string) $read, $field);
                    }
                }
                $optionals($child, $path, $seen);
            }
        };
        $optionals($node, '', []);
        // Entries judge no shape themselves, so one pass over what the rest can change is enough.
        $shaped = array_map('strval', array_keys($index));
        foreach ($entries as $entry) {
            foreach ($entry['reads'] as $read) $add($read, $entry['target']);
            foreach ($shaped as $changed) {
                foreach ($entry['reads'] as $read) {
                    if (isset($index[$changed][$read])) {
                        $add($changed, $entry['target']);
                        break;
                    }
                }
            }
        }
        // Rules read an excluded field as absent, so what decides that decides what they answer too,
        // through as many fields as exclude one another in turn.
        $size = static function () use (&$index): int {
            $sum = 0;
            foreach ($index as $fields) $sum += count($fields);
            return $sum;
        };
        for ($before = -1; $hides !== [] && $before !== $size();) {
            $before = $size();
            foreach ($hides as $hide) {
                $by = $hide['by'];
                $field = $hide['field'];
                foreach (array_map('strval', array_keys($index)) as $read) {
                    if ($read === $field || str_starts_with($read, $field.'.') || str_starts_with($read, $field.'[')) {
                        foreach (array_keys($index[$read]) as $target) $add($by, (string) $target);
                    }
                }
            }
        }
        // One read at a time, so each set is let go as its list is made.
        foreach (array_keys($index) as $read) $index[$read] = array_map('strval', array_keys($index[$read]));
        return $index;
    }

    /**
     * A path as readsOf writes it, with `[]` for every index, and the indexes it held in order.
     *
     * @param array<int, PathStep> $steps
     * @return array{path: string, indexes: array<int, int>}
     */
    public static function canonicalRead(array $steps): array
    {
        $path = '';
        $indexes = [];
        foreach ($steps as $step) {
            if ($step->kind === PathStep::KEY) {
                $path = Paths::joinKey($path, (string) $step->key);
            } elseif ($step->kind === PathStep::VALUES) {
                $path = Paths::joinPaths($path, '*');
            } else {
                $path .= '[]';
                if ($step->kind === PathStep::INDEX) $indexes[] = (int) $step->index;
            }
        }
        return ['path' => $path, 'indexes' => $indexes];
    }

    /**
     * A dependent's path for a form library, with the indexes of the field that changed where the two
     * share a list, so a row's dependents are that row's: `items[].price` for `items.2.room` is
     * `items.2.price`. A list they do not share keeps `[]`.
     *
     * @param array<int, int> $indexes
     */
    public static function placeIndexes(string $dependent, string $changed, array $indexes): string
    {
        $steps = Paths::parse($dependent);
        $changedSteps = Paths::parse($changed);
        $same = static fn(PathStep $step, ?PathStep $other): bool => $other !== null && $step->kind === $other->kind && ($step->kind !== PathStep::KEY || $step->key === $other->key);
        $list = 0;
        $unshared = false;
        $placed = [];
        foreach ($steps as $at => $step) {
            if ($step->kind !== PathStep::ITEMS || $unshared) {
                $placed[] = $step;
                continue;
            }
            // The same list in both, reached by the same fields, and an index the change names.
            $shared = $list < count($indexes);
            for ($index = 0; $shared && $index <= $at; $index++) $shared = $same($steps[$index], $changedSteps[$index] ?? null);
            if (!$shared) {
                $unshared = true;
                $placed[] = $step;
                continue;
            }
            $placed[] = new PathStep(PathStep::INDEX, null, $indexes[$list++]);
        }
        return Paths::format($placed);
    }

    /**
     * The fields required now in a value, by dots with each row's index, with each node's matching
     * mutations applied for the value at it, inside the objects and rows the value holds, and those of
     * them without a value.
     *
     * @param mixed $node
     * @param mixed $value
     * @return array{required: array<int, string>, missing: array<int, string>}
     */
    /** Whether a field holds an object: its own, a schema's it references, a nullable one or one with variants. @param mixed $field */
    private static function holdsObject($field, Store $resolver): bool
    {
        $node = Engine::resolveNode($field, $resolver);
        if ($node === null) return false;
        return Derived::isObjectNode($node) || Variants::of($node, $resolver) !== null || Derived::isObjectNode(Derived::nonNullBranch($node, $resolver));
    }

    /**
     * Whether a value is one of a field's choices now, or the field has none. A list of choices is, while one of its
     * items still is.
     *
     * @param mixed $field
     * @param mixed $value
     */
    private static function isChoice($field, $value, Store $resolver): bool
    {
        $options = Derived::options($field, $resolver);
        if ($options === []) return true;
        $offered = static function ($item) use ($options): bool {
            foreach ($options as $option) {
                if (Values::same(Values::plain($option->value), $item)) return true;
            }
            return false;
        };
        if (is_array($value) && Values::isList($value)) {
            foreach ($value as $item) {
                if ($offered($item)) return true;
            }
            return false;
        }
        return $offered($value);
    }

    public static function progressOf($node, $value, Closure $adjust, Store $resolver, ?callable $read = null): array
    {
        $required = [];
        $missing = [];
        $visit = static function ($current, string $at, $value, array $seen) use (&$visit, &$required, &$missing, $adjust, $resolver, $read): void {
            $resolved = $adjust($current, $value);
            $followed = $seen;
            while ($resolved instanceof \stdClass && is_string(Values::get($resolved, 'schema'))) {
                $key = $resolved->schema;
                if (in_array($key, $followed, true)) return;
                $followed[] = $key;
                $resolved = $adjust(Engine::referenceOf($resolved, $resolver), $value);
            }
            if (!$resolved instanceof \stdClass) return;
            // The variant the value says it is, or the branch that takes it, such as a nullable object's.
            $branch = Variants::variantFor($resolved, $value, $resolver);
            if ($branch === null && Values::isList(Values::get($resolved, 'oneOf'))) $branch = Engine::soleBranch($resolved, $value, $resolver);
            if ($branch !== null) {
                $visit($branch, $at, $value, $followed);
                return;
            }
            // An empty PHP array is an empty object where the schema does not say it is a list.
            if ($value === [] && Values::get($resolved, 'type') !== 'array' && !Values::has($resolved, 'items')) $value = new \stdClass();
            if (is_array($value)) {
                $items = Values::get($resolved, 'items');
                if ($items === null || !Values::isList($value)) return;
                foreach ($value as $index => $item) $visit($items, Paths::joinPaths($at, (string) $index), $item, $followed);
                return;
            }
            if (!$value instanceof \stdClass) return;
            $properties = Values::get($resolved, 'properties');
            $properties = $properties instanceof \stdClass ? $properties : null;
            $keys = Engine::requiredKeys($resolved, $value);
            foreach ($keys as $name => $trigger) {
                $name = (string) $name;
                $field = Values::get($properties, $name);
                // An object is no field to fill: its own required fields are, below.
                if (Values::get($field, 'excluded') === true || self::holdsObject($field, $resolver)) continue;
                $path = Paths::joinKey($at, $name);
                $required[] = $path;
                // A field with nothing, an empty list, or a value that is no longer one of its choices is missing.
                // The choices it has now, such as those a lookup by another field gives.
                $choices = $read !== null && $field instanceof \stdClass && Keywords::readKeywords($field) !== [] ? Keywords::describeNode($field, $read, $value) : $field;
                if (!property_exists($value, $name) || $value->{$name} === [] || !self::isChoice($choices, $value->{$name}, $resolver)) $missing[] = $path;
            }
            if ($properties !== null) {
                // In name order, which every SDK can follow whatever its maps keep. A required object nothing was
                // entered for counts what it asks for.
                $names = Values::keys($properties);
                sort($names, SORT_STRING);
                foreach ($names as $name) {
                    $field = $properties->{$name};
                    if (property_exists($value, $name)) {
                        $visit($field, Paths::joinKey($at, $name), $value->{$name}, $followed);
                    } elseif (array_key_exists($name, $keys) && Values::get($field, 'excluded') !== true && self::holdsObject($field, $resolver)) {
                        $visit($field, Paths::joinKey($at, $name), new \stdClass(), $followed);
                    }
                }
            }
        };
        $visit($node, '', $value, []);
        return ['required' => $required, 'missing' => $missing];
    }
}
