<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\CompareVersions;
use Featurevisor\Conditions;
use Featurevisor\Mutations;
use Featurevisor\Schemas\Issue;

/**
 * Compiles schema nodes, as the datafile holds them, into validators: the port
 * of the JavaScript package's engine. A validator is a closure of the value,
 * the Run and the Position.
 *
 * @internal
 */
final class Engine
{
    /**
     * References a walk follows inside one another. Only a schema that references itself
     * without reading deeper into the value gets this far, so the walk fails closed there.
     */
    public const MAX_REFERENCE_DEPTH = 128;

    /** Issues after which an object's issues could not trust the values they compare. */
    /**
     * Issues after which an object's issues could not trust the values they compare, format among them,
     * since the operators that read timestamps and versions cannot compare a value that is neither.
     */
    private const SHAPE_CODES = ['type', 'required', 'enum', 'const', 'additionalProperties', 'oneOf', 'schemaNotFound', 'format'];
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    /**
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     */
    public static function lookup(array $mpath = [], array $scopes = [], ?string $title = null, ?string $own = null): Lookup
    {
        return new Lookup($mpath, $scopes, $title, $own);
    }

    /** Where a key an object has no field for sits, worded by the object's messages, without a title of its own. */
    private static function untitled(Position $at, string $key): Position
    {
        return new Position([...$at->path, $key], self::lookup($at->lookup->mpath, $at->lookup->scopes));
    }

    private static function nothing(): Closure
    {
        return static function ($value, Run $run, Position $at): void {
        };
    }

    /**
     * Reports an issue where the position says: its path, and the lookup that words it.
     *
     * @param array<string, mixed> $params
     */
    public static function report(Run $run, Position $at, string $code, array $params, ?string $own = null): void
    {
        $run->failed = true;
        if (in_array($code, self::SHAPE_CODES, true)) $run->shapes[] = $at->path;
        if ($run->trial) return;

        // The field's title, so a message can say {title} is required.
        if ($at->lookup->title !== null) $params['title'] = $at->lookup->title;
        $message = Messages::choose($code, $params, $at, $run->sources, $own);
        $run->issues[] = new Issue($message, $at->path, $code, Values::native($params), $run->schema);
    }

    /**
     * Hands each issue from an index on to the instance's translator, the last step of its
     * wording, once mutations have named theirs, so a translator sees the mutation too.
     */
    public static function translate(Run $run, int $from = 0): void
    {
        if ($run->translate === null) return;
        for ($index = $from; $index < count($run->issues); $index++) {
            $issue = $run->issues[$index];
            $translated = ($run->translate)($issue, $run->sources->info);
            if (is_string($translated)) $run->issues[$index] = $issue->withMessage($translated);
        }
    }

    /**
     * Where a missing field's issue sits: at the field, worded by the messages for that field, with its title.
     *
     * @param array<int, string|int> $path
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     * @param mixed $field
     */
    public static function missingField(array $path, array $mpath, array $scopes, $field, Store $resolver): Position
    {
        return new Position($path, self::lookup($mpath, self::ownScopes($field, count($mpath), $resolver, $scopes), self::titleOf($field, $resolver)));
    }

    /**
     * A node's annotations, over those of the schema it references, so the reference's own win.
     *
     * @param mixed $node
     * @param array<int, string> $seen
     */
    public static function annotationsOf($node, Store $resolver, array $seen = []): ?\stdClass
    {
        if (!$node instanceof \stdClass) return null;
        $own = Values::get($node, 'annotations');
        $own = $own instanceof \stdClass ? $own : null;
        $key = Values::get($node, 'schema');
        if (!is_string($key) || in_array($key, $seen, true)) return $own;

        $referenced = self::annotationsOf($resolver->node($key), $resolver, [...$seen, $key]);
        if ($referenced !== null && $own !== null) return (object) array_replace(get_object_vars($referenced), get_object_vars($own));
        return $own ?? $referenced;
    }

    /** @param mixed $node */
    public static function titleOf($node, Store $resolver): ?string
    {
        $title = Values::get(self::annotationsOf($node, $resolver), 'title');
        return is_string($title) ? $title : null;
    }

    /**
     * What an enum's options annotation says about one value, keyed by the value, or its JSON text.
     *
     * @param mixed $value
     */
    public static function optionEntry(\stdClass $node, $value): ?\stdClass
    {
        return self::entryOf(Values::get(Values::get($node, 'annotations'), 'options'), $value);
    }

    /**
     * @param mixed $options
     * @param mixed $value
     */
    private static function entryOf($options, $value): ?\stdClass
    {
        if (!$options instanceof \stdClass) return null;
        $entry = Values::get($options, is_string($value) ? $value : Values::stringify($value));
        return $entry instanceof \stdClass ? $entry : null;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<int, mixed> $entries
     */
    private static function putTitles(array &$params, array $entries): void
    {
        $titles = array_map(static fn($entry) => Values::get($entry, 'title'), $entries);
        if ($titles !== [] && count(array_filter($titles, 'is_string')) === count($titles)) $params['titles'] = $titles;
    }

    /**
     * Schema messages around a field: its own node's, and a referenced schema's root's.
     *
     * @param mixed $node
     * @param array<int, Scope> $scopes
     * @param array<int, string> $seen
     * @return array<int, Scope>
     */
    public static function ownScopes($node, int $base, Store $resolver, array $scopes, array $seen = []): array
    {
        if (!$node instanceof \stdClass) return $scopes;
        $messages = Values::get($node, 'messages');
        if ($messages instanceof \stdClass) $scopes[] = new Scope($messages, $base);
        $key = Values::get($node, 'schema');
        if (is_string($key) && !in_array($key, $seen, true)) {
            $scopes = self::ownScopes($resolver->node($key), $base, $resolver, $scopes, [...$seen, $key]);
        }
        return $scopes;
    }

    /**
     * The node a reference resolves to, through any chain of references.
     *
     * @param mixed $node
     */
    public static function resolveNode($node, Store $resolver): ?\stdClass
    {
        $seen = [];
        $current = $node;
        while ($current instanceof \stdClass) {
            $key = Values::get($current, 'schema');
            if (!is_string($key)) return $current;
            if (in_array($key, $seen, true)) return null;
            $seen[] = $key;
            $current = $resolver->node($key);
        }
        return null;
    }

    /** @return array<int, string>|null */
    private static function branchKinds(\stdClass $resolved): ?array
    {
        if (Values::isList(Values::get($resolved, 'oneOf'))) return null;
        $type = Values::get($resolved, 'type');
        if ($type !== null && $type !== '' && $type !== false) return [$type === 'integer' ? 'number' : (is_string($type) ? $type : Values::stringify($type))];
        if (Values::has($resolved, 'const')) return [Values::kindOf($resolved->const)];
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return array_values(array_unique(array_map([Values::class, 'kindOf'], $enum)));
        return null;
    }

    /** Whether a node is a oneOf whose every branch is a const, a list of choices like an enum. */
    public static function isConstList(\stdClass $node, Store $resolver): bool
    {
        $branches = Values::get($node, 'oneOf');
        if (!Values::isList($branches) || $branches === []) return false;
        foreach ($branches as $branch) {
            if (!Values::has(self::resolveNode($branch, $resolver), 'const')) return false;
        }
        return true;
    }

    private static function compileConstList(\stdClass $node, Store $resolver): Closure
    {
        $branches = $node->oneOf;
        return static function ($value, Run $run, Position $at) use ($branches, $resolver): void {
            $options = array_map(static fn($branch) => Values::get(self::resolveNode($branch, $resolver), 'const'), $branches);
            foreach ($options as $option) {
                if (Values::same($value, $option)) return;
            }
            $params = ['options' => $options];
            self::putTitles($params, array_map(static fn($branch) => self::annotationsOf($branch, $resolver), $branches));
            self::report($run, $at, 'enum', $params);
        };
    }

    private static function compileOneOf(\stdClass $node, Store $resolver): Closure
    {
        if (self::isConstList($node, $resolver)) return self::compileConstList($node, $resolver);

        $branchNodes = $node->oneOf;
        $branches = array_map(static fn($branch) => self::compileNode($branch, $resolver), $branchNodes);
        // The branch that takes each kind of value, when no two take the same kind, kept while the branches resolve to the same nodes.
        $cached = null;
        return static function ($value, Run $run, Position $at) use ($branchNodes, $branches, $resolver, &$cached): void {
            // Read each time, since a branch's reference can resolve to another schema.
            $nodes = array_map(static fn($branch): ?\stdClass => self::resolveNode($branch, $resolver), $branchNodes);
            if ($cached === null || $cached[0] !== $nodes) {
                // Disjoint when every branch can say what it takes and no kind repeats across them.
                $select = [];
                foreach ($nodes as $index => $resolved) {
                    $kinds = $resolved === null ? null : self::branchKinds($resolved);
                    if ($kinds === null) {
                        $select = null;
                        break;
                    }
                    foreach ($kinds as $kind) {
                        if (isset($select[$kind])) {
                            $select = null;
                            break 2;
                        }
                        $select[$kind] = $index;
                    }
                }
                $cached = [$nodes, $select];
            }
            $select = $cached[1];
            if ($select !== null) {
                // The value's type selects a branch, whose own issues are the ones reported.
                $kind = Values::kindOf($value);
                if ($value === [] && !isset($select['array'])) {
                    // An empty PHP array is an empty object where no branch takes an array.
                    $kind = 'object';
                    $value = new \stdClass();
                }
                if (isset($select[$kind])) {
                    $branches[$select[$kind]]($value, $run, $at);
                } else {
                    self::report($run, $at, 'oneOf', ['matches' => 0]);
                }
                return;
            }
            $matches = 0;
            foreach ($branches as $branch) {
                $trial = $run->trialRun();
                $branch($value, $trial, $at);
                if (!$trial->failed) $matches++;
            }
            if ($matches !== 1) self::report($run, $at, 'oneOf', ['matches' => $matches]);
        };
    }

    /** @return int|float|null */
    private static function numberKeyword(\stdClass $node, string $key)
    {
        $value = Values::get($node, $key);
        return Values::isNumber($value) ? $value : null;
    }

    private static function compileString(\stdClass $node, Store $resolver): Closure
    {
        $minLength = self::numberKeyword($node, 'minLength');
        $maxLength = self::numberKeyword($node, 'maxLength');
        $format = Values::get($node, 'format');
        $source = Values::get($node, 'pattern');
        $source = is_string($source) ? $source : null;
        $pattern = $source === null ? null : Patterns::compile($source);
        return static function ($value, Run $run, Position $at) use ($minLength, $maxLength, $format, $source, $pattern, $resolver): void {
            if ($format === 'date-time' && Conditions::getPortableTimestamp($value) === null) {
                self::report($run, $at, 'format', ['format' => $format]);
            } elseif ($format === 'semver' && !CompareVersions::isValidVersion($value)) {
                self::report($run, $at, 'format', ['format' => $format]);
            }
            if ($minLength !== null || $maxLength !== null) {
                $length = Values::length($value);
                if ($minLength !== null && $length < $minLength) self::report($run, $at, 'minLength', ['minLength' => $minLength, 'length' => $length]);
                if ($maxLength !== null && $length > $maxLength) self::report($run, $at, 'maxLength', ['maxLength' => $maxLength, 'length' => $length]);
            }
            if ($source !== null) {
                if ($pattern === null) {
                    // A pattern PCRE cannot compile fails closed, since no value can be shown to match it.
                    $resolver->unsupportedPattern($source);
                    self::report($run, $at, 'pattern', ['pattern' => $source]);
                } elseif (!Patterns::matches($pattern, $value)) {
                    self::report($run, $at, 'pattern', ['pattern' => $source]);
                }
            }
        };
    }

    private static function compileNumber(\stdClass $node): Closure
    {
        $minimum = self::numberKeyword($node, 'minimum');
        $maximum = self::numberKeyword($node, 'maximum');
        return static function ($value, Run $run, Position $at) use ($minimum, $maximum): void {
            if ($minimum !== null && (float) $value < (float) $minimum) self::report($run, $at, 'minimum', ['minimum' => $minimum, 'value' => $value]);
            if ($maximum !== null && (float) $value > (float) $maximum) self::report($run, $at, 'maximum', ['maximum' => $maximum, 'value' => $value]);
        };
    }

    private static function compileArray(\stdClass $node, Store $resolver): Closure
    {
        $minItems = self::numberKeyword($node, 'minItems');
        $maxItems = self::numberKeyword($node, 'maxItems');
        $items = Values::has($node, 'items') ? self::compileNode($node->items, $resolver) : null;
        $unique = Values::get($node, 'uniqueItems') === true;
        return static function ($value, Run $run, Position $at) use ($minItems, $maxItems, $items, $unique): void {
            $count = count($value);
            if ($minItems !== null && $count < $minItems) self::report($run, $at, 'minItems', ['minItems' => $minItems, 'count' => $count]);
            if ($maxItems !== null && $count > $maxItems) self::report($run, $at, 'maxItems', ['maxItems' => $maxItems, 'count' => $count]);
            if ($unique) {
                for ($index = 1; $index < $count; $index++) {
                    for ($earlier = 0; $earlier < $index; $earlier++) {
                        if (Values::same($value[$earlier], $value[$index])) {
                            self::report($run, $at, 'uniqueItems', ['index' => $index]);
                            break 2;
                        }
                    }
                }
            }
            $mpath = [...$at->lookup->mpath, '[]'];
            foreach ($value as $index => $item) {
                $position = new Position([...$at->path, $index], self::lookup($mpath, $at->lookup->scopes));
                if ($items !== null) {
                    $items($item, $run, $position);
                } elseif (!is_string($item)) {
                    // An array without items holds strings only.
                    self::report($run, $position, 'type', ['type' => 'string', 'received' => Values::kindOf($item)]);
                }
            }
        };
    }

    private static function compileObject(\stdClass $node, Store $resolver): Closure
    {
        $properties = Values::get($node, 'properties');
        $properties = $properties instanceof \stdClass ? $properties : null;
        // Fields by their names as strings, the keys of the values validated.
        $fields = Values::entries($properties);
        $compiled = array_map(static fn($property) => self::compileNode($property, $resolver), $fields);
        $required = array_values(array_filter(Values::isList(Values::get($node, 'required')) ? $node->required : [], 'is_string'));
        $hasAdditional = Values::has($node, 'additionalProperties');
        $additional = $hasAdditional ? $node->additionalProperties : null;
        $compiledAdditional = $additional instanceof \stdClass ? self::compileNode($additional, $resolver) : null;
        // Anything but true or a schema, false included, takes no key beyond properties.
        $closed = $hasAdditional && $additional !== true && $compiledAdditional === null;
        return static function ($value, Run $run, Position $at) use ($properties, $fields, $compiled, $required, $additional, $compiledAdditional, $closed, $resolver): void {
            // Each key `required` lists must be there, whatever `properties` holds.
            foreach ($required as $key) {
                if (property_exists($value, $key)) continue;
                // A missing key's issue is at the key, worded by the messages for that field, with its title.
                $missing = self::missingField([...$at->path, $key], [...$at->lookup->mpath, $key], $at->lookup->scopes, $fields[$key] ?? null, $resolver);
                self::report($run, $missing, 'required', ['key' => $key]);
            }
            foreach (Values::entries($value) as $key => $child) {
                if (array_key_exists($key, $compiled)) {
                    $compiled[$key]($child, $run, new Position([...$at->path, $key], self::lookup([...$at->lookup->mpath, $key], $at->lookup->scopes)));
                } elseif ($additional === true) {
                    continue;
                } elseif ($compiledAdditional !== null) {
                    $compiledAdditional($child, $run, new Position([...$at->path, $key], self::lookup([...$at->lookup->mpath, '*'], $at->lookup->scopes)));
                } elseif ($properties !== null || $closed) {
                    // An extra key has no field of its own, so the object that rejects it words its issue, without a title.
                    self::report($run, self::untitled($at, $key), 'additionalProperties', ['key' => $key]);
                } elseif (!Values::isPrimitive($child)) {
                    // Without properties or additionalProperties, an object is flat.
                    self::report($run, self::untitled($at, $key), 'type', ['type' => 'primitive', 'received' => Values::kindOf($child)]);
                }
            }
        };
    }

    /** @param mixed $value */
    private static function typeMatches(string $type, $value): bool
    {
        switch ($type) {
            case 'string': return is_string($value);
            case 'integer': return Values::isInteger($value);
            case 'number': return Values::isFiniteNumber($value);
            case 'boolean': return is_bool($value);
            case 'array': return Values::isList($value);
            // An empty PHP array is an empty object where a schema wants one, as PHP decodes {} with arrays.
            case 'object': return $value instanceof \stdClass || $value === [];
            default: return true;
        }
    }

    private static function compileRules(\stdClass $node, Store $resolver): Closure
    {
        $reference = Values::get($node, 'schema');
        if (is_string($reference)) {
            return static function ($value, Run $run, Position $at) use ($reference, $resolver): void {
                if ($run->depth >= self::MAX_REFERENCE_DEPTH) {
                    $resolver->referenceTooDeep($run->schema);
                    self::report($run, $at, 'refineError', []);
                    return;
                }
                $target = $resolver->resolve($reference);
                if ($target === null) {
                    self::report($run, $at, 'schemaNotFound', ['schema' => $reference]);
                    return;
                }
                $run->depth++;
                try {
                    $target[1]($value, $run, $at);
                } finally {
                    $run->depth--;
                }
            };
        }
        if (Values::isList(Values::get($node, 'oneOf'))) return self::compileOneOf($node, $resolver);

        // A listed timestamp must still be one, so its typed rules run after the value matches.
        $typed = Values::get($node, 'format') === 'date-time' ? self::compileTyped($node, $resolver) : null;
        if (Values::has($node, 'const')) {
            $constant = $node->const;
            return static function ($value, Run $run, Position $at) use ($constant, $typed): void {
                if (!Values::same($value, $constant)) {
                    self::report($run, $at, 'const', ['const' => $constant]);
                } elseif ($typed !== null) {
                    $typed($value, $run, $at);
                }
            };
        }
        $enum = Values::get($node, 'enum');
        if (Values::isList($enum)) {
            // Only the options annotation is kept, never the node, which its validator is cached by.
            $options = Values::get(Values::get($node, 'annotations'), 'options');
            return static function ($value, Run $run, Position $at) use ($enum, $options, $typed): void {
                foreach ($enum as $option) {
                    if (Values::same($value, $option)) {
                        if ($typed !== null) $typed($value, $run, $at);
                        return;
                    }
                }
                $params = ['options' => $enum];
                self::putTitles($params, array_map(static fn($option) => self::entryOf($options, $option), $enum));
                self::report($run, $at, 'enum', $params);
            };
        }
        return self::compileTyped($node, $resolver);
    }

    /** A node's rules by its type: the type itself, then the keywords that type takes. */
    private static function compileTyped(\stdClass $node, Store $resolver): Closure
    {
        $declared = Values::get($node, 'type');
        $type = is_string($declared) ? $declared : null;
        // A type it does not know, such as null or an inherited name like constructor, fails every value.
        $unknown = Values::has($node, 'type') && !in_array($declared, self::TYPES, true);
        // With a type, only its own keywords can apply, so only they are compiled.
        $string = $type === null || $type === 'string' ? self::compileString($node, $resolver) : null;
        $number = $type === null || $type === 'integer' || $type === 'number' ? self::compileNumber($node) : null;
        $array = $type === null || $type === 'array' ? self::compileArray($node, $resolver) : null;
        $object = $type === null || $type === 'object' ? self::compileObject($node, $resolver) : null;
        return static function ($value, Run $run, Position $at) use ($declared, $type, $unknown, $string, $number, $array, $object): void {
            if ($unknown || ($type !== null && !self::typeMatches($type, $value))) {
                self::report($run, $at, 'type', ['type' => $declared, 'received' => Values::kindOf($value)]);
                return;
            }
            if ($value === [] && $type === 'object') {
                if ($object !== null) $object(new \stdClass(), $run, $at);
            } elseif (is_string($value)) {
                if ($string !== null) $string($value, $run, $at);
            } elseif (Values::isNumber($value)) {
                if ($number !== null) $number($value, $run, $at);
            } elseif (Values::isList($value)) {
                if ($array !== null) $array($value, $run, $at);
            } elseif ($value instanceof \stdClass) {
                if ($object !== null) $object($value, $run, $at);
            }
        };
    }

    /**
     * The value at a dot path inside a value, for input leaves, or Values::absent().
     *
     * @param mixed $value
     * @return mixed
     */
    public static function readInput($value, string $path)
    {
        $current = $value;
        foreach (explode('.', $path) as $part) {
            if ($current instanceof \stdClass) {
                if (!property_exists($current, $part)) return Values::absent();
                $current = $current->{$part};
            } elseif (Values::isList($current)) {
                // A list's own keys are its indexes and its length, as JavaScript reads items.0.name.
                if ($part === 'length') {
                    $current = count($current);
                    continue;
                }
                if (preg_match(Paths::INDEX, $part) !== 1 || (int) $part >= count($current)) return Values::absent();
                $current = $current[(int) $part];
            } else {
                return Values::absent();
            }
        }
        return $current;
    }

    /** @param mixed $value */
    public static function inputReader($value): Closure
    {
        return static fn(string $path) => self::readInput($value, $path);
    }

    /**
     * Where the rule an issue reports sits in a node's rules, such as
     * properties.taxId.pattern, and whether the walk reached it, which it does
     * not through a reference or a oneOf.
     *
     * @param array<int, string|int> $path
     * @return array{0: array<int, string>, 1: bool}
     */
    private static function ruleOf(\stdClass $rules, array $path, string $code): array
    {
        // A missing or an extra key is a rule of the object around it.
        $steps = in_array($code, ['required', 'additionalProperties'], true) ? array_slice($path, 0, -1) : $path;
        $at = [];
        $current = $rules;
        foreach ($steps as $step) {
            $node = $current instanceof \stdClass ? $current : new \stdClass();
            $properties = Values::get($node, 'properties');
            if (is_string($step) && Values::has($properties, $step)) {
                array_push($at, 'properties', $step);
                $current = $properties->{$step};
            } elseif (is_int($step) && Values::get($node, 'items') instanceof \stdClass) {
                $at[] = 'items';
                $current = $node->items;
            } elseif (Values::get($node, 'additionalProperties') instanceof \stdClass) {
                $at[] = 'additionalProperties';
                $current = $node->additionalProperties;
            } else {
                return [$at, false];
            }
        }
        if ($code === 'required') {
            $at[] = 'required';
        } elseif ($code === 'additionalProperties') {
            array_push($at, 'properties', (string) $path[count($path) - 1]);
        } else {
            $at[] = $code;
        }
        return [$at, true];
    }

    /**
     * Whether an operation's path reaches a rule, as a prefix of it or, when the rule was reached, beyond it.
     *
     * @param array<int, mixed> $operation
     * @param array<int, string> $rule
     */
    private static function reaches(array $operation, array $rule, bool $whole): bool
    {
        $shared = min(count($operation), count($rule));
        for ($index = 0; $index < $shared; $index++) {
            $part = $operation[$index];
            // A selector picks an item by its fields, as any item can.
            if (!$part instanceof \stdClass && !is_array($part) && $part !== $rule[$index]) return false;
        }
        return count($operation) <= count($rule) || $whole;
    }

    /** @param mixed $node */
    public static function hasMutations($node): bool
    {
        $mutations = Values::get($node, 'mutations');
        return Values::isList($mutations) && $mutations !== [];
    }

    /**
     * Which of a node's mutations match the value at it, as an id such as "0,2,".
     *
     * @param mixed $value
     */
    public static function matchingMutations(\stdClass $node, $value, Closure $match): string
    {
        // input reads the value at this node, so a mutation in address reads the address's own fields.
        $reader = self::inputReader($value);
        $id = '';
        foreach ($node->mutations as $index => $mutation) {
            if ($match(Values::get($mutation, 'conditions'), $reader)) $id .= $index.',';
        }
        return $id;
    }

    /**
     * A mutation's operations as the SDK's interpreter takes them.
     *
     * @param mixed $operations
     * @return mixed
     */
    private static function operations($operations)
    {
        if (!Values::isList($operations)) return $operations;
        return array_map(static function ($operation) {
            if (!$operation instanceof \stdClass) return $operation;
            $converted = [];
            foreach (get_object_vars($operation) as $key => $item) {
                $converted[$key] = $key === 'path' ? Values::native($item) : $item;
            }
            return $converted;
        }, $operations);
    }

    /**
     * The indexes of the mutations an id such as "0,2," names.
     *
     * @return array<int, int>
     */
    private static function matched(string $id): array
    {
        return $id === '' ? [] : array_map('intval', explode(',', rtrim($id, ',')));
    }

    /**
     * The rules a node has under each combination of its mutations, kept so a view's nodes are
     * the same objects for the same matches, and so their validators are kept too.
     *
     * @var \WeakMap<\stdClass, array<string, \stdClass>>|null
     */
    private static ?\WeakMap $mutated = null;

    /** A node's rules with the mutations an id names applied in order, without mutations. */
    public static function mutatedRules(\stdClass $node, string $id): \stdClass
    {
        self::$mutated ??= new \WeakMap();
        $byId = self::$mutated[$node] ?? [];
        if (isset($byId[$id])) return $byId[$id];
        $rules = clone $node;
        unset($rules->mutations);
        foreach (self::matched($id) as $index) {
            $rules = Mutations::apply($rules, self::operations(Values::get($node->mutations[$index], 'operations')));
        }
        if (!$rules instanceof \stdClass) throw new \UnexpectedValueException('Mutations of a schema node must keep it an object');
        $byId[$id] = $rules;
        self::$mutated[$node] = $byId;
        return $rules;
    }

    /**
     * A node whose rules change under conditions: each value is validated
     * against the node with every mutation whose conditions match applied, in
     * order. Each combination of matches compiles once and is kept for the node.
     * An issue whose rule a matching mutation set or changed names the last such mutation.
     */
    private static function compileMutations(\stdClass $node, Store $resolver): Closure
    {
        // A copy, so the validator never holds the node it is kept for.
        $node = clone $node;
        $mutations = $node->mutations;
        // The paths each mutation's operations change, by the mutation's index.
        $changed = array_map(static fn($mutation): array => array_map(static function ($operation): array {
            $path = Values::get($operation, 'path');
            return is_array($path) ? $path : [];
        }, Values::isList(Values::get($mutation, 'operations')) ? $mutation->operations : []), $mutations);
        $variants = [];
        return static function ($value, Run $run, Position $at) use ($node, $mutations, $changed, &$variants, $resolver): void {
            $id = self::matchingMutations($node, $value, $run->match);
            if (!isset($variants[$id])) {
                try {
                    $rules = self::mutatedRules($node, $id);
                    $variants[$id] = [self::compileNode($rules, $resolver), $rules, self::matched($id), null];
                } catch (\Throwable $error) {
                    $variants[$id] = [null, new \stdClass(), [], $error];
                }
            }
            [$validate, $rules, $matched, $failure] = $variants[$id];
            if ($validate === null) {
                // Operations the interpreter refuses fail closed: no value can be shown to meet rules nobody can read.
                $resolver->mutationFailed($run->schema, $failure);
                self::report($run, $at, 'refineError', []);
                return;
            }
            $start = count($run->issues);
            $validate($value, $run, $at);
            // Without a matching mutation, no issue names one.
            if ($matched === []) return;

            for ($position = $start; $position < count($run->issues); $position++) {
                $issue = $run->issues[$position];
                // A mutation inside the node applies last, so its claim stands.
                if ($issue->mutation !== null) continue;
                // An issue entry's issue sits at its own path, so the mutation is one that changed issues.
                if ($issue->code === 'refine') {
                    $sets = static fn(array $path): bool => in_array('issues', $path, true);
                } else {
                    [$rule, $whole] = self::ruleOf($rules, array_slice($issue->path, count($at->path)), $issue->code);
                    $sets = static fn(array $path): bool => self::reaches($path, $rule, $whole);
                }
                foreach (array_reverse($matched) as $index) {
                    foreach ($changed[$index] as $path) {
                        if (!$sets($path)) continue;
                        $key = Values::get($mutations[$index], 'key');
                        $run->issues[$position] = $issue->withMutation(is_string($key) ? $key : null);
                        break 2;
                    }
                }
            }
        };
    }

    /**
     * An object's issues: after its own rules, each entry whose conditions match
     * reports its issue at its path, with that field's title and the messages
     * around it. An entry waits while an issue of shape sits at or inside its
     * path, or anywhere in the object for an entry without one, as a check in
     * code does, or at or inside a field its conditions read.
     */
    private static function compileIssues(\stdClass $node, Closure $rules, Store $resolver): Closure
    {
        // A copy, so the validator never holds the node it is kept for.
        $node = clone $node;
        $entries = $node->issues;
        // Each entry's own path, then the fields its conditions read, as steps.
        $waits = [];
        foreach ($entries as $index => $entry) {
            $path = $entry instanceof \stdClass ? Values::get($entry, 'path') : null;
            $own = [is_string($path) && $path !== '' ? explode('.', $path) : []];
            if ($entry instanceof \stdClass) {
                Views::inputsOf(Values::get($entry, 'conditions'), static function (string $read) use (&$own): void {
                    $own[] = explode('.', $read);
                });
            }
            $waits[$index] = $own;
        }
        return static function ($value, Run $run, Position $at) use ($node, $entries, $rules, $resolver, $waits): void {
            $before = count($run->shapes);
            $rules($value, $run, $at);
            if (!$value instanceof \stdClass) return;

            $found = array_map(static fn (array $path): array => array_slice($path, count($at->path)), array_slice($run->shapes, $before));
            $reader = self::inputReader($value);
            foreach ($entries as $index => $entry) {
                if (self::waitsFor($found, $waits[$index])) continue;
                if (!$entry instanceof \stdClass || !($run->match)(Values::get($entry, 'conditions'), $reader)) continue;
                // The entry's own path, read once with the fields it waits for.
                $parts = $waits[$index][0];
                $scopes = $at->lookup->scopes;
                $field = $node;
                foreach ($parts as $depth => $part) {
                    $field = Values::get(Values::get(self::resolveNode($field, $resolver), 'properties'), $part);
                    $scopes = self::ownScopes($field, count($at->lookup->mpath) + $depth + 1, $resolver, $scopes);
                }
                $title = $parts === [] ? $at->lookup->title : self::titleOf($field, $resolver);
                $message = Values::get($entry, 'message');
                $target = new Position([...$at->path, ...$parts], self::lookup([...$at->lookup->mpath, ...$parts], $scopes, $title, is_string($message) ? $message : null));
                self::report($run, $target, 'refine', ['refine' => Values::get($entry, 'key')]);
            }
        };
    }

    /**
     * Whether an issue of shape sits at or inside one of the paths an entry waits on.
     *
     * @param array<int, array<int, string|int>> $found
     * @param array<int, array<int, string>> $waits
     */
    private static function waitsFor(array $found, array $waits): bool
    {
        foreach ($found as $path) {
            foreach ($waits as $wait) {
                if (count($path) < count($wait)) continue;
                $inside = true;
                foreach ($wait as $index => $part) {
                    if ((string) $path[$index] !== $part) {
                        $inside = false;
                        break;
                    }
                }
                if ($inside) return true;
            }
        }
        return false;
    }

    /**
     * Compiles a schema node into a validator, with its messages and title in scope.
     *
     * @param mixed $node
     */
    public static function compileNode($node, Store $resolver): Closure
    {
        if (!$node instanceof \stdClass) return self::nothing();
        if (self::hasMutations($node)) return self::compileMutations($node, $resolver);

        $rules = self::compileRules($node, $resolver);
        $issues = Values::get($node, 'issues');
        if (Values::isList($issues) && $issues !== []) $rules = self::compileIssues($node, $rules, $resolver);
        $messages = Values::get($node, 'messages');
        $messages = $messages instanceof \stdClass ? $messages : null;
        $title = Values::get(Values::get($node, 'annotations'), 'title');
        $title = is_string($title) ? $title : null;
        if ($messages === null && $title === null) return $rules;

        return static function ($value, Run $run, Position $at) use ($rules, $messages, $title): void {
            $scopes = $messages !== null ? [...$at->lookup->scopes, new Scope($messages, count($at->lookup->mpath))] : $at->lookup->scopes;
            // A reference's own title wins over the title of the schema it references.
            $found = self::lookup($at->lookup->mpath, $scopes, $at->lookup->title ?? $title, $at->lookup->own);
            $rules($value, $run, new Position($at->path, $found));
        };
    }
}
