<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\Schemas\FieldConstraints;
use Featurevisor\Schemas\RenderAs;
use Featurevisor\Schemas\SchemaOption;

/**
 * What a handle derives from its node: constraints, choices, what a field renders as, field order and annotations.
 *
 * @internal
 */
final class Derived
{
    /**
     * The branch a nullable field's rules come from: a oneOf whose other branches only allow null.
     *
     * @param mixed $value
     */
    public static function nonNullBranch(\stdClass $node, Store $resolver, $value = null): ?\stdClass
    {
        if (!Values::isList(Values::get($node, 'oneOf'))) return $node;
        $branches = [];
        foreach ($node->oneOf as $branch) {
            $resolved = Engine::resolveNode($branch, $resolver, $value);
            if ($resolved === null || (Values::has($resolved, 'const') && $resolved->const === null)) continue;
            $branches[] = $resolved;
        }
        return count($branches) === 1 ? $branches[0] : null;
    }

    /**
     * The branch that holds the rules of a nullable node, or null for a node that is not one.
     *
     * @param mixed $value
     */
    public static function nullableOf(\stdClass $node, Store $resolver, $value = null): ?\stdClass
    {
        return Values::isList(Values::get($node, 'oneOf')) ? self::nonNullBranch($node, $resolver, $value) : null;
    }

    /**
     * The node a field's rules are read from: what it references, and a nullable one's other branch.
     *
     * @param mixed $node
     */
    private static function rulesOf($node, Store $resolver): ?\stdClass
    {
        $resolved = Engine::resolveNode($node, $resolver);
        return $resolved === null ? null : self::nonNullBranch($resolved, $resolver);
    }

    /** Whether a field holds an object: its own, a schema's it references, a nullable one or one with variants. @param mixed $field */
    public static function holdsObject($field, Store $resolver): bool
    {
        $node = Engine::resolveNode($field, $resolver);
        if ($node === null) return false;
        return self::isObjectNode($node) || self::isObjectNode(self::nonNullBranch($node, $resolver));
    }

    /**
     * Whether an empty PHP array in a field is an empty object, as associative JSON decoding gives `{}`: where the field
     * holds an object, or a `oneOf` takes one and no list.
     *
     * @param mixed $field
     */
    public static function wantsObject($field, Store $resolver): bool
    {
        if (self::holdsObject($field, $resolver)) return true;
        $node = Engine::resolveNode($field, $resolver);
        if ($node === null || !Values::isList(Values::get($node, 'oneOf'))) return false;
        $branch = Engine::soleBranch($node, [], $resolver);
        return $branch !== null && self::holdsObject($branch, $resolver);
    }

    /** @param mixed $node */
    public static function isObjectNode($node): bool
    {
        return $node instanceof \stdClass
            && (Values::get($node, 'type') === 'object' || (!Values::has($node, 'type') && Values::get($node, 'properties') instanceof \stdClass));
    }

    /**
     * Whether a node takes null: a const null, an enum listing it, or a oneOf branch that does.
     *
     * @param mixed $node
     * @param array<int, \stdClass> $seen
     */
    public static function takesNull($node, Store $resolver, array $seen = []): bool
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || in_array($resolved, $seen, true)) return false;
        $seen[] = $resolved;
        if (Values::has($resolved, 'const')) return $resolved->const === null;
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return in_array(null, $enum, true);
        $branches = Values::get($resolved, 'oneOf');
        if (!Values::isList($branches)) return false;
        foreach ($branches as $branch) {
            if (self::takesNull($branch, $resolver, $seen)) return true;
        }
        return false;
    }

    /**
     * Whether choices are a box to tick: booleans, null aside, with one answer, such as `const: true` for accepting
     * terms. Two answers, `true` and `false`, are a yes or no question, which no unticked box can answer.
     *
     * @param array<int, mixed>|null $values
     */
    private static function isBox(?array $values): bool
    {
        if ($values === null) return false;
        $boolean = false;
        foreach ($values as $value) {
            if (is_bool($value)) {
                $boolean = true;
            } elseif ($value !== null) {
                return false;
            }
        }
        return $boolean && (!in_array(true, $values, true) || !in_array(false, $values, true));
    }

    private static function emptyFails(\stdClass $rules, Store $resolver): bool
    {
        $type = Values::get($rules, 'type');
        if ($type === 'array') {
            $minItems = Values::get($rules, 'minItems');
            return Values::isNumber($minItems) && $minItems > 0;
        }
        $values = self::valuesOf($rules, $resolver);
        if ($values === null) return $type !== 'boolean';
        return !self::isBox($values) || !in_array(false, $values, true);
    }

    /**
     * A number's min, max and step. An integer above an exclusive bound starts at the next one, and a
     * multiple at the next multiple, since a browser counts steps from min. A decimal has no next
     * value, so its exclusive bound stays.
     *
     * @return array{min: int|float|null, max: int|float|null, step: int|float|null}
     */
    private static function rangeOf(\stdClass $rules): array
    {
        [$minimum, $maximum, $exclusiveMinimum, $exclusiveMaximum, $multipleOf] = Engine::numbersOf($rules);
        $integer = Values::get($rules, 'type') === 'integer';
        if ($exclusiveMinimum === null && $exclusiveMaximum === null && !$multipleOf && !$integer) {
            return ['min' => $minimum, 'max' => $maximum, 'step' => null];
        }
        $step = $integer ? ($multipleOf ?: 1) : null;
        $limit = static function ($bound, $exclusive, callable $round, int $towards) use ($integer, $step) {
            $limits = [];
            if ($bound !== null) $limits[] = $bound;
            if ($exclusive !== null) $limits[] = $integer && Values::isInteger($exclusive) ? $exclusive + $towards : $exclusive;
            if ($limits === []) return null;
            $tightest = $towards === 1 ? max($limits) : min($limits);
            if ($step === null) return $tightest;
            // Adding zero turns the -0 that rounding up a negative can give into 0.
            $stepped = $round($tightest / $step) * $step + 0;
            return Values::isInteger($stepped) && abs($stepped) < 9007199254740992 ? (int) $stepped : $stepped;
        };
        return [
            'min' => $limit($minimum, $exclusiveMinimum, 'ceil', 1),
            'max' => $limit($maximum, $exclusiveMaximum, 'floor', -1),
            'step' => $step,
        ];
    }

    /** @param mixed $node */
    public static function constraints($node, bool $required, Store $resolver): FieldConstraints
    {
        $resolved = Engine::resolveNode($node, $resolver);
        $rules = $resolved === null ? null : self::nonNullBranch($resolved, $resolver);
        $isRequired = $required && !self::takesNull($resolved, $resolver) && ($rules === null || self::emptyFails($rules, $resolver));
        if ($rules === null) return new FieldConstraints($isRequired);

        $number = static fn(string $key) => Values::isNumber(Values::get($rules, $key)) ? $rules->{$key} : null;
        switch (Values::get($rules, 'type')) {
            case 'string':
                $minLength = $number('minLength');
                $maxLength = $number('maxLength');
                return new FieldConstraints($isRequired, $minLength === null ? null : (int) $minLength, $maxLength === null ? null : (int) $maxLength);
            case 'integer':
            case 'number':
                $range = self::rangeOf($rules);
                return new FieldConstraints($isRequired, null, null, $range['min'], $range['max'], $range['step']);
            default:
                $list = Values::get($rules, 'type') === 'array';
                $minItems = $list ? $number('minItems') : null;
                $maxItems = $list ? $number('maxItems') : null;
                return new FieldConstraints($isRequired, null, null, null, null, null, $list, $minItems === null ? null : (int) $minItems, $maxItems === null ? null : (int) $maxItems);
        }
    }

    /**
     * What a read finds for each field of an object, by dot path. Nested objects are walked too, and a read that finds null skips the field.
     * Only an object that comes back to itself along the way stops the walk, so one used by two fields, such as an address, is walked for each.
     *
     * @template T
     * @param mixed $node
     * @param callable(mixed, bool): ?T $read The field's node, and whether the object requires it.
     * @return array<string, T>
     */
    private static function byPath($node, Store $resolver, callable $read): array
    {
        $result = [];
        $collect = static function (\stdClass $current, string $prefix, array $seen) use (&$collect, &$result, $resolver, $read): void {
            if (in_array($current, $seen, true)) return;
            $seen[] = $current;
            $properties = Values::get($current, 'properties');
            if (!$properties instanceof \stdClass) return;
            $required = Values::isList(Values::get($current, 'required')) ? $current->required : [];
            foreach (get_object_vars($properties) as $key => $child) {
                $key = (string) $key;
                // A key a path would read otherwise is quoted, as a handle's path writes it.
                $path = Paths::joinKey($prefix, $key);
                $found = $read($child, in_array($key, $required, true));
                if ($found !== null) $result[$path] = $found;
                $resolved = self::rulesOf($child, $resolver);
                if ($resolved !== null && self::isObjectNode($resolved)) $collect($resolved, $path, $seen);
            }
        };
        $resolved = self::rulesOf($node, $resolver);
        if ($resolved !== null && self::isObjectNode($resolved)) $collect($resolved, '', []);
        return $result;
    }

    /**
     * @param mixed $node
     * @return array<string, FieldConstraints>
     */
    public static function fieldConstraints($node, Store $resolver): array
    {
        return self::byPath($node, $resolver, static fn($child, bool $required): FieldConstraints => self::constraints($child, $required, $resolver));
    }

    /**
     * @param mixed $node
     * @param array<int, \stdClass> $seen The nodes on the way, so a loop stops while two branches naming one schema both count.
     * @return array<int, SchemaOption>|null
     */
    private static function choices($node, Store $resolver, bool $branch = false, array $seen = []): ?array
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || in_array($resolved, $seen, true)) return null;
        $seen[] = $resolved;
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) {
            return array_map(static fn($value) => SchemaOption::fromSchema($value, Engine::optionEntry($resolved, $value)), $enum);
        }
        if (Values::has($resolved, 'const')) {
            return [SchemaOption::fromSchema($resolved->const, $branch ? Engine::annotationsOf($node, $resolver) : null)];
        }
        if (Values::isList(Values::get($resolved, 'oneOf'))) {
            // Only a list of choices gives its branches' annotations to the choices. Any other branch's are a field's.
            $listed = Engine::isConstList($resolved, $resolver);
            $result = [];
            foreach ($resolved->oneOf as $each) {
                $found = self::choices($each, $resolver, $listed, $seen);
                if ($found === null) return null;
                foreach ($found as $option) {
                    $repeated = false;
                    foreach ($result as $other) {
                        if (Values::same($other->schemaValue(), $option->schemaValue())) $repeated = true;
                    }
                    if (!$repeated) $result[] = $option;
                }
            }
            return $result;
        }
        if (Values::get($resolved, 'type') === 'array' && Values::has($resolved, 'items')) {
            return self::choices($resolved->items, $resolver, false, $seen);
        }
        return null;
    }

    /**
     * @param mixed $node
     * @return array<int, mixed>|null
     */
    private static function valuesOf($node, Store $resolver): ?array
    {
        $choices = self::choices($node, $resolver);
        return $choices === null ? null : array_map(static fn(SchemaOption $option) => $option->schemaValue(), $choices);
    }

    /**
     * @param mixed $node
     * @return array<int, SchemaOption>
     */
    public static function options($node, Store $resolver): array
    {
        return self::choices($node, $resolver) ?? [];
    }

    /**
     * @param mixed $node
     * @return array<string, array<int, SchemaOption>>
     */
    public static function fieldOptions($node, Store $resolver): array
    {
        return self::byPath($node, $resolver, static fn($child): ?array => self::choices($child, $resolver));
    }

    /**
     * The keys of an object's fields, the ones its order lists first, then the rest in name order,
     * by code point, as every SDK orders them.
     *
     * @param mixed $node
     * @return array<int, string>
     */
    public static function fieldKeys($node, Store $resolver): array
    {
        $resolved = self::rulesOf($node, $resolver);
        $properties = Values::get($resolved, 'properties');
        if (!$properties instanceof \stdClass) return [];
        $keys = Values::keys($properties);
        $order = Values::get(Engine::annotationsOf($node, $resolver), 'order') ?? Values::get(Values::get($resolved, 'annotations'), 'order');
        $first = [];
        foreach (Values::isList($order) ? $order : [] as $key) {
            if (is_string($key) && in_array($key, $keys, true) && !in_array($key, $first, true)) $first[] = $key;
        }
        $rest = array_values(array_diff($keys, $first));
        sort($rest, SORT_STRING);
        return [...$first, ...$rest];
    }

    /**
     * Whether an object takes keys its properties do not list: any, for one without properties.
     *
     * @param mixed $node
     */
    public static function allowsOtherKeys($node, Store $resolver): bool
    {
        $resolved = self::rulesOf($node, $resolver);
        if ($resolved === null) return false;
        $additional = Values::get($resolved, 'additionalProperties');
        return $additional === true || $additional instanceof \stdClass || !Values::get($resolved, 'properties') instanceof \stdClass;
    }

    /**
     * @param mixed $node
     * @return array<string, mixed>
     */
    public static function annotations($node, Store $resolver): array
    {
        $annotations = Engine::annotationsOf($node, $resolver);
        $native = Values::native($annotations ?? new \stdClass());
        return is_array($native) ? $native : [];
    }

    /**
     * What a node's rules say a field renders as, or null for a oneOf of shapes.
     *
     * @param mixed $node
     * @param array<int, \stdClass> $seen The nodes on the way, so a schema that comes back to itself, such as a list of such lists, stops.
     */
    public static function renderAs($node, Store $resolver, array $seen = []): ?string
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || in_array($resolved, $seen, true)) return null;
        $seen[] = $resolved;
        if (Values::isList(Values::get($resolved, 'enum')) || Values::has($resolved, 'const') || Engine::isConstList($resolved, $resolver)) {
            return self::isBox(self::valuesOf($resolved, $resolver)) ? RenderAs::BOOLEAN : RenderAs::SELECT;
        }
        if (Values::isList(Values::get($resolved, 'oneOf'))) {
            // A nullable field is what its other branch is.
            $rules = self::nonNullBranch($resolved, $resolver);
            return $rules === null ? null : self::renderAs($rules, $resolver, $seen);
        }
        switch (Values::get($resolved, 'type')) {
            case 'string':
                $format = Values::get($resolved, 'format');
                return $format === 'date' || $format === 'date-time' ? $format : ($format === 'semver' ? RenderAs::VERSION : RenderAs::TEXT);
            case 'array':
                return self::renderAs(Values::get($resolved, 'items'), $resolver, $seen) === RenderAs::SELECT ? RenderAs::MULTISELECT : RenderAs::LIST;
            case 'integer':
            case 'number':
                return RenderAs::NUMBER;
            case 'boolean':
                return RenderAs::BOOLEAN;
            default:
                return self::isObjectNode($resolved) ? RenderAs::OBJECT : null;
        }
    }
}
