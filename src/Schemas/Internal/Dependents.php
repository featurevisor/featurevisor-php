<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * Which fields to validate again when another changes.
 *
 * @internal
 */
final class Dependents
{
    /**
     * Which fields, relative to a node, to validate again when another changes: for each field the
     * conditions of a mutation or an issue entry read, at any depth and through references, the fields
     * that mutation changes and the field that entry reports at, whether its conditions match now or
     * not, as `readsOf` writes paths. An entry's `params` read too, since its message words what they
     * read. An entry also waits while a field it reads, or its own, is malformed, so what can change the
     * rules there changes the entry's answer, and any rule reads an excluded field as absent.
     *
     * `index` holds those fields, and `reaching` those of them whose rules change inside them too, where
     * the others are only asked for or told of.
     *
     * @param mixed $node
     * @return array{index: array<string, array<int, string>>, reaching: array<string, array<int, string>>}
     */
    public static function dependentsOf($node, Store $resolver): array
    {
        // Targets are the keys of a set for each read, in the order found. PHP makes a key such as `-5` a number.
        $index = [];
        $reaching = [];
        $entries = [];
        // The fields a field excludes or asks for, by that field.
        $decides = [];
        // The places that hold an object, which is there once it is asked for, even with no value in it, each with the
        // fields it then requires.
        $objects = [];
        // The places whose `required` a mutation writes, and those it writes whole, which can change what an object
        // always requires.
        $rewritten = [];
        // The fields mutations require in an object, by the object's place.
        $brought = [];
        // What mutations write, by its place, and the fields they write whole, which the schema need not list.
        $parts = [];
        $wholes = [];
        // The field that tells an object's variants apart, by the object's place.
        $telling = [];
        $add = static function (string $read, string $target, bool $reaches = false) use (&$index, &$reaching): void {
            if ($target === '' || $target === $read) return;
            $index[$read][$target] = true;
            if ($reaches) $reaching[$read][$target] = true;
        };
        // A field told of what is inside it is a dependent of itself, so a change inside finds it.
        $addSelf = static function (string $target) use (&$index): void {
            if ($target !== '') $index[$target][$target] = true;
        };
        // Choosing another variant takes away the fields of the one before.
        $takesAway = static function (string $by, string $field) use ($add, &$decides): void {
            $add($by, $field, true);
            $decides[] = ['by' => $by, 'field' => $field, 'excludes' => true];
        };
        $choose = static function (\stdClass $current, string $at) use ($addSelf, $takesAway, &$telling, $resolver): void {
            $variants = Variants::of($current, $resolver);
            // Items that repeat, and a value that fits no shape or several, are told at the list and the choice.
            if (Values::get($current, 'uniqueItems') === true || ($variants === null && Derived::nonNullBranch($current, $resolver) === null)) $addSelf($at);
            if ($variants === null) return;
            $by = Paths::joinKey($at, $variants['key']);
            $telling[$at] = $by;
            foreach ($variants['branches'] as $branch) {
                foreach (Values::keys(Values::get($branch['node'], 'properties')) as $name) $takesAway($by, Paths::joinKey($at, $name));
            }
        };
        $visit = static function ($current, string $at, array $seen, ?string $owner) use (&$visit, $add, $choose, &$entries, &$decides, &$rewritten, &$brought, &$parts, &$wholes, $resolver): void {
            if (!$current instanceof \stdClass) return;
            if ($owner !== null) {
                foreach (Keywords::readKeywords($current) as $keyword) {
                    Keywords::inputsOfSource($current->{$keyword}, static function (string $path) use ($add, $owner, $at): void {
                        $add(Views::joinDots($owner, $path), $at);
                    });
                }
            }
            $writes = Views::writesOf($current, $resolver);
            $listed = static function (string $field, string $keyword) use ($writes): array {
                $values = [];
                foreach ($writes as $write) {
                    if ($write['written']['at'] === $field && ($write['written']['rest'][0] ?? null) === $keyword) $values[] = Values::get($write['operation'], 'value');
                }
                return $values;
            };
            foreach ($writes as $write) {
                $written = $write['written'];
                $operation = $write['operation'];
                $part = $written['part'];
                $place = Views::placed($at, $written['at']);
                $whole = $written['rest'] === [];
                $keyword = $written['rest'][0] ?? null;
                $fields = self::changedFields($operation, $written, $listed, $resolver);
                // A field written whole, or in another variant, is excluded, or not, as what is written says.
                $excludes = $whole || $keyword === 'oneOf' || (property_exists($operation, 'value') && $part instanceof \stdClass
                    && Views::someNode($part, $resolver, static fn(\stdClass $each): bool => Values::has($each, 'excluded')));
                if ($whole || $keyword === 'required') $rewritten[] = $place;
                $parts[] = ['at' => $place, 'part' => $part];
                if ($whole && $written['owner'] !== null) $wholes[] = ['at' => $place, 'owner' => Views::placed($at, $written['owner']), 'inBranch' => $written['inBranch']];
                $brought[$place] ??= [];
                self::namesIn(Values::get($part, 'required'), $brought[$place]);
                $reaches = !self::listsFields($written);
                $required = $keyword === 'required';
                Engine::inputsOf(Values::get($write['mutation'], 'conditions'), static function (string $path) use ($fields, $add, $at, $reaches, $required, $excludes, &$decides): void {
                    foreach ($fields as $field) {
                        $add(Views::joinDots($at, $path), Views::placed($at, $field), $reaches);
                        if ($excludes || $required) $decides[] = ['by' => Views::joinDots($at, $path), 'field' => Views::placed($at, $field), 'excludes' => $excludes];
                    }
                });
                // What it writes reads once the mutation matches, as what the node holds does.
                $visit($part, $place, $seen, Views::ownerOf($at, $written, $owner));
                if ($keyword === 'oneOf' && Values::get($operation, 'op') !== 'remove') $choose(self::reshapedBy($operation, $written, $resolver), $place);
            }
            $issues = Values::get($current, 'issues');
            if (Values::isList($issues)) {
                foreach ($issues as $entry) {
                    if (!$entry instanceof \stdClass) continue;
                    $path = Values::get($entry, 'path');
                    $target = is_string($path) ? Views::joinDots($at, $path) : $at;
                    $reads = [];
                    Engine::inputsOf(Values::get($entry, 'conditions'), static function (string $read) use (&$reads, $at): void {
                        $reads[] = Views::joinDots($at, $read);
                    });
                    $params = Values::get($entry, 'params');
                    if ($params instanceof \stdClass) {
                        foreach (get_object_vars($params) as $param) {
                            Keywords::inputsOfSource($param, static function (string $read) use (&$reads, $at): void {
                                $reads[] = Views::joinDots($at, $read);
                            });
                        }
                    }
                    $entries[] = ['reads' => $reads, 'target' => $target];
                }
            }
            $choose($current, $at);
            $dependent = Values::get($current, 'dependentRequired');
            if ($dependent instanceof \stdClass) {
                foreach (get_object_vars($dependent) as $trigger => $brings) {
                    $names = [];
                    self::namesIn($brings, $names);
                    $by = Paths::joinKey($at, (string) $trigger);
                    foreach ($names as $name) {
                        $add($by, Paths::joinKey($at, $name));
                        $decides[] = ['by' => $by, 'field' => Paths::joinKey($at, $name), 'excludes' => false];
                    }
                }
            }
            $key = Values::get($current, 'schema');
            if (is_string($key) && !in_array($key, $seen, true)) $visit(Engine::referenceOf($current, $resolver), $at, [...$seen, $key], $owner);
            foreach (Views::childrenOf($current) as [$child, $name, $many]) {
                $visit(
                    $child,
                    Views::childPath($at, $name, $many),
                    $seen,
                    $name !== null || $many === '*' ? $at : $owner
                );
            }
        };
        $visit($node, '', [], null);
        $added = [];
        foreach ($wholes as ['at' => $at, 'owner' => $owner, 'inBranch' => $inBranch]) {
            if ($inBranch && isset($telling[$owner])) $takesAway($telling[$owner], $at);
            $added[$at] = true;
        }
        foreach ($parts as ['at' => $at, 'part' => $part]) self::pathsInside($part, $at, $resolver, $added);
        // An optional object left with no values once read is not there, so each field inside one decides whether its
        // own fields are asked for, at every depth, the fields mutations add too. One its parent always requires is
        // there whatever its fields hold, so they decide nothing.
        $optional = static function ($child, string $path, bool $always, array $seen) use (&$objects, &$added, $brought, $add, $resolver): void {
            if (!self::canHoldObject($child, $resolver)) return;
            $listed = [];
            $required = array_fill_keys($brought[$path] ?? [], true);
            self::ownFields($child, $resolver, $listed, $required, $seen);
            $paths = static fn(array $names): array => array_map(static fn($name): string => Paths::joinKey($path, (string) $name), array_keys($names));
            // Two variants can each hold a group of one name.
            $objects[$path] = array_merge($objects[$path] ?? [], $paths($required));
            if ($always) return;
            $fields = $paths($listed + $required);
            $found = [];
            self::pathsInside($child, $path, $resolver, $found, $seen);
            foreach ($added as $field => $unused) {
                if (self::isInside((string) $field, $path)) $found[$field] = true;
            }
            foreach ($found as $read => $unused) {
                foreach ($fields as $field) $add((string) $read, $field);
            }
        };
        $optionals = static function ($current, string $at, array $seen) use (&$optionals, $optional, &$rewritten, $resolver): void {
            if (!$current instanceof \stdClass) return;
            $key = Values::get($current, 'schema');
            if (is_string($key)) {
                if (!in_array($key, $seen, true)) $optionals(Engine::referenceOf($current, $resolver), $at, [...$seen, $key]);
                return;
            }
            foreach (Views::childrenOf($current) as [$child, $name, $many]) {
                $path = Views::childPath($at, $name, $many);
                // Items, open values and branches are never left out for being empty, and a mutation can change what
                // the parent requires.
                $required = Values::get($current, 'required');
                $always = $name === null || (Values::isList($required) && in_array($name, $required, true)
                    && !in_array($at, $rewritten, true) && !Derived::takesNull($child, $resolver));
                $optional($child, $path, $always, $seen);
                $optionals($child, $path, $seen);
            }
        };
        $optionals($node, '', []);
        foreach ($parts as ['at' => $at, 'part' => $part]) {
            if (isset($added[$at])) $optional($part, $at, false, []);
            $optionals($part, $at, []);
        }
        foreach ($decides as ['by' => $by, 'field' => $field, 'excludes' => $excludes]) {
            if ($excludes) continue;
            foreach ($objects[$field] ?? [] as $required) $add($by, $required);
        }
        // Entries judge no shape themselves, so one pass over what the rest can change is enough.
        $shaped = array_map('strval', array_keys($index));
        foreach ($entries as $entry) {
            foreach ($entry['reads'] as $read) $add($read, $entry['target']);
            $addSelf($entry['target']);
            $waitsFor = [...$entry['reads'], $entry['target']];
            foreach ($shaped as $changed) {
                foreach ($index[$changed] as $field => $unused) {
                    $field = (string) $field;
                    foreach ($waitsFor as $each) {
                        if ($field === $each || self::isInside($field, $each) || (self::isInside($each, $field) && isset($reaching[$changed][$field]))) {
                            $add($changed, $entry['target']);
                            break 2;
                        }
                    }
                }
            }
        }
        // Rules read an excluded field as absent, which changes what holds it too, and an empty object as there only
        // once it is asked for. So what decides either decides what they answer too, through as many fields as decide
        // about one another in turn.
        $known = [];
        foreach ($index as $read => $unused) $known[$read] = true;
        foreach ($decides as ['by' => $by]) $known[$by] = true;
        $known = array_map('strval', array_keys($known));
        $leads = [];
        foreach ($decides as ['by' => $by, 'field' => $field, 'excludes' => $excludes]) {
            foreach ($known as $read) {
                if ($read === $field
                    ? $excludes || isset($objects[$field])
                    : $excludes && (self::isInside($read, $field) || self::isInside($field, $read))) $leads[$by][$read] = true;
            }
        }
        // What each field names before any of this is added, since a walk reaches every step itself.
        $own = $index;
        foreach ($leads as $by => $unused) {
            $by = (string) $by;
            // The list grows while it is walked, and the set keeps each read in it once.
            $found = [$by];
            $met = [$by => true];
            for ($at = 0; $at < count($found); $at++) {
                foreach ($leads[$found[$at]] ?? [] as $next => $ignored) {
                    if (isset($met[$next])) continue;
                    $met[$next] = true;
                    $found[] = (string) $next;
                }
            }
            foreach ($found as $read) {
                foreach ($own[$read] ?? [] as $target => $ignored) $add($by, (string) $target, isset($reaching[$read][$target]));
            }
        }
        // One read at a time, so each set is let go as its list is made.
        foreach (array_keys($index) as $read) $index[$read] = array_map('strval', array_keys($index[$read]));
        foreach (array_keys($reaching) as $read) $reaching[$read] = array_map('strval', array_keys($reaching[$read]));
        return ['index' => $index, 'reaching' => $reaching];
    }

    /**
     * A node with the shapes of its `oneOf` as an operation that writes some leaves them.
     *
     * @param array<string, mixed> $written
     */
    private static function reshapedBy(\stdClass $operation, array $written, Store $resolver): \stdClass
    {
        $node = Engine::followNode($written['before'], $resolver);
        $shapes = Values::get($node, 'oneOf');
        $rest = $written['rest'];
        $set = Values::get($operation, 'op') === 'set';
        // The whole list, one shape in the place of another, or one beside the others.
        $others = [];
        foreach (Values::isList($shapes) ? $shapes : [] as $at => $shape) {
            if (!$set || (count($rest) > 1 && $at !== $rest[1])) $others[] = $shape;
        }
        $value = Values::get($operation, 'value');
        $made = $node === null ? new \stdClass() : clone $node;
        $made->oneOf = array_merge($others, Values::isList($value) ? $value : [$value]);
        return $made;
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
     * Whether an operation writes into `required` or `dependentRequired`, the keywords that list an object's fields, so
     * the fields it names are asked for or not, and no more.
     *
     * @param array<string, mixed> $written
     */
    private static function listsFields(array $written): bool
    {
        $keyword = $written['rest'][0] ?? null;
        return $keyword === 'required' || $keyword === 'dependentRequired';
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
        $at = $written['at'];
        if (self::listsFields($written)) {
            $keyword = $written['rest'][0];
            $names = [];
            self::namesIn(Values::get($operation, 'value'), $names);
            $op = Values::get($operation, 'op');
            if ($op === 'set' || $op === 'remove') {
                self::namesIn(Values::get($written['before'], $keyword), $names);
                foreach ($listed($at, $keyword) as $other) self::namesIn($other, $names);
                // A change to one use of a schema comes after the schema's own, so it undoes those too.
                foreach ($written['past'] as $past) {
                    foreach (Views::writesOf($past['node'], $resolver) as $write) {
                        if (Views::placed($past['at'], $write['written']['at']) === $at && ($write['written']['rest'][0] ?? null) === $keyword) {
                            self::namesIn(Values::get($write['operation'], 'value'), $names);
                        }
                    }
                }
            }
            return array_map(static fn(string $name): string => Paths::joinKey($at, $name), $names);
        }
        return $at !== '' ? [$at] : [];
    }

    /** Whether a path as `readsOf` writes it leads inside what another does. */
    private static function isInside(string $path, string $around): bool
    {
        $next = $path[strlen($around)] ?? '';
        return ($next === '.' || $next === '[') && str_starts_with($path, $around);
    }

    /**
     * Whether a field's rules can take an object, so it can be there with nothing in it.
     *
     * @param mixed $field
     */
    private static function canHoldObject($field, Store $resolver): bool
    {
        $node = $field instanceof \stdClass && is_string(Values::get($field, 'schema')) ? Engine::referenceOf($field, $resolver) : $field;
        return $node instanceof \stdClass && (Values::get($node, 'type') === 'object' || Values::get($node, 'properties') instanceof \stdClass || Values::isList(Values::get($node, 'oneOf')));
    }

    /**
     * Collects the names of an object's own fields, its variants' too, and of those it requires, since an open object
     * can require a key it does not list.
     *
     * @param mixed $node
     * @param array<string, bool> $listed
     * @param array<string, bool> $required
     * @param array<int, string> $seen
     */
    private static function ownFields($node, Store $resolver, array &$listed, array &$required, array $seen = []): void
    {
        if (!$node instanceof \stdClass) return;
        $key = Values::get($node, 'schema');
        if (is_string($key)) {
            if (!in_array($key, $seen, true)) self::ownFields(Engine::referenceOf($node, $resolver), $resolver, $listed, $required, [...$seen, $key]);
            return;
        }
        $properties = Values::get($node, 'properties');
        if ($properties instanceof \stdClass) {
            foreach (Values::keys($properties) as $name) $listed[$name] = true;
        }
        $names = Values::get($node, 'required');
        if (Values::isList($names)) {
            foreach ($names as $name) $required[(string) $name] = true;
        }
        $branches = Values::get($node, 'oneOf');
        if (Values::isList($branches)) {
            foreach ($branches as $branch) self::ownFields($branch, $resolver, $listed, $required, $seen);
        }
    }

    /**
     * Collects the path of everything inside a node at a place, at every depth.
     *
     * @param mixed $node
     * @param array<string, bool> $found
     * @param array<int, string> $seen
     */
    private static function pathsInside($node, string $at, Store $resolver, array &$found, array $seen = []): void
    {
        if (!$node instanceof \stdClass) return;
        $key = Values::get($node, 'schema');
        if (is_string($key)) {
            if (!in_array($key, $seen, true)) self::pathsInside(Engine::referenceOf($node, $resolver), $at, $resolver, $found, [...$seen, $key]);
            return;
        }
        foreach (Views::childrenOf($node) as [$child, $name, $many]) {
            $path = Views::childPath($at, $name, $many);
            if ($name !== null || $many !== null) $found[$path] = true;
            self::pathsInside($child, $path, $resolver, $found, $seen);
        }
    }

    /**
     * A path as readsOf writes it, with `[]` for every index.
     *
     * @param array<int, PathStep> $steps
     */
    public static function canonicalRead(array $steps): string
    {
        return Paths::format(array_map(static fn(PathStep $step): PathStep => $step->kind === PathStep::INDEX ? new PathStep(PathStep::ITEMS) : $step, $steps));
    }

    /**
     * A dependent's path for a form library, by the row and the key of the field that changed where the two share a
     * list or an open object, so a row's dependents are that row's: `items[].price` for `items.2.room` is
     * `items.2.price`, and `labels.*.note` for `labels.nl.text` is `labels.nl.note`. What they do not share keeps `[]`
     * and `*`. `$read` is what the change was found by, as `readsOf` writes it.
     *
     * @param array<int, PathStep> $changed
     */
    public static function placeDependent(string $dependent, string $read, array $changed): string
    {
        $readSteps = Paths::parse($read);
        $shared = true;
        $placed = [];
        foreach (Paths::parse($dependent) as $at => $step) {
            $other = $readSteps[$at] ?? null;
            $shared = $shared && $at < count($changed) && $other !== null && $step->kind === $other->kind
                && ($step->kind !== PathStep::KEY || $step->key === $other->key);
            $placed[] = $shared ? $changed[$at] : $step;
        }
        return Paths::format($placed);
    }
}
