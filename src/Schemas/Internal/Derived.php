<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\Schemas\Constraints;
use Featurevisor\Schemas\SchemaOption;

/**
 * What a handle derives from its node: constraints, choices, kind, field order and annotations.
 *
 * @internal
 */
final class Derived
{
    private const MAX_DEPTH = 64;

    private static function nonNullBranch(\stdClass $node, Store $resolver): ?\stdClass
    {
        if (!Values::isList(Values::get($node, 'oneOf'))) return $node;
        $branches = [];
        foreach ($node->oneOf as $branch) {
            $resolved = Engine::resolveNode($branch, $resolver);
            if ($resolved === null || (Values::has($resolved, 'const') && $resolved->const === null)) continue;
            $branches[] = $resolved;
        }
        return count($branches) === 1 ? $branches[0] : null;
    }

    /** @param mixed $node */
    private static function isObjectNode($node): bool
    {
        return $node instanceof \stdClass
            && (Values::get($node, 'type') === 'object' || (!Values::has($node, 'type') && Values::get($node, 'properties') instanceof \stdClass));
    }

    /** @param mixed $node */
    private static function takesNull($node, Store $resolver, int $depth = 0): bool
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || $depth > self::MAX_DEPTH) return false;
        if (Values::has($resolved, 'const')) return $resolved->const === null;
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return in_array(null, $enum, true);
        $branches = Values::get($resolved, 'oneOf');
        if (!Values::isList($branches)) return false;
        foreach ($branches as $branch) {
            if (self::takesNull($branch, $resolver, $depth + 1)) return true;
        }
        return false;
    }

    /** @param array<int, mixed>|null $values */
    private static function isBooleanChoice(?array $values): bool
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
        return $boolean;
    }

    private static function emptyFails(\stdClass $rules, Store $resolver): bool
    {
        $type = Values::get($rules, 'type');
        if ($type === 'boolean') return false;
        if ($type === 'array') {
            $minItems = Values::get($rules, 'minItems');
            return Values::isNumber($minItems) && $minItems > 0;
        }
        $values = self::valuesOf($rules, $resolver);
        return !self::isBooleanChoice($values) || !in_array(false, $values ?? [], true);
    }

    /** @param mixed $node */
    public static function constraints($node, bool $required, Store $resolver): Constraints
    {
        $resolved = Engine::resolveNode($node, $resolver);
        $rules = $resolved === null ? null : self::nonNullBranch($resolved, $resolver);
        $isRequired = $required && !self::takesNull($resolved, $resolver) && ($rules === null || self::emptyFails($rules, $resolver));
        if ($rules === null) return new Constraints($isRequired);

        $number = static fn(string $key) => Values::isNumber(Values::get($rules, $key)) ? $rules->{$key} : null;
        switch (Values::get($rules, 'type')) {
            case 'string':
                $minLength = $number('minLength');
                $maxLength = $number('maxLength');
                return new Constraints($isRequired, $minLength === null ? null : (int) $minLength, $maxLength === null ? null : (int) $maxLength);
            case 'integer':
            case 'number':
                return new Constraints($isRequired, null, null, $number('minimum'), $number('maximum'), $rules->type === 'integer' ? 1 : null);
            default:
                return new Constraints($isRequired, null, null, null, null, null, Values::get($rules, 'type') === 'array');
        }
    }

    /**
     * @param mixed $node
     * @return array<string, Constraints>
     */
    public static function fieldConstraints($node, Store $resolver): array
    {
        $result = [];
        $collect = static function (\stdClass $current, string $prefix, int $depth) use (&$collect, &$result, $resolver): void {
            $properties = Values::get($current, 'properties');
            if (!$properties instanceof \stdClass || $depth > self::MAX_DEPTH) return;
            $required = Values::isList(Values::get($current, 'required')) ? $current->required : [];
            foreach (Values::entries($properties) as $key => $child) {
                $path = $prefix.$key;
                $result[$path] = self::constraints($child, in_array($key, $required, true), $resolver);
                $resolved = Engine::resolveNode($child, $resolver);
                if (self::isObjectNode($resolved)) $collect($resolved, $path.'.', $depth + 1);
            }
        };
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved !== null && self::isObjectNode($resolved)) $collect($resolved, '', 0);
        return $result;
    }

    /**
     * @param mixed $node
     * @return array<int, SchemaOption>|null
     */
    private static function choices($node, Store $resolver, bool $branch = false, int $depth = 0): ?array
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || $depth > self::MAX_DEPTH) return null;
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
                $found = self::choices($each, $resolver, $listed, $depth + 1);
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
            return self::choices($resolved->items, $resolver, false, $depth + 1);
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
        $result = [];
        $collect = static function (\stdClass $current, string $prefix, int $depth) use (&$collect, &$result, $resolver): void {
            $properties = Values::get($current, 'properties');
            if (!$properties instanceof \stdClass || $depth > self::MAX_DEPTH) return;
            foreach (Values::entries($properties) as $key => $child) {
                $path = $prefix.$key;
                $found = self::choices($child, $resolver);
                if ($found !== null) $result[$path] = $found;
                $resolved = Engine::resolveNode($child, $resolver);
                if (self::isObjectNode($resolved)) $collect($resolved, $path.'.', $depth + 1);
            }
        };
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved !== null && self::isObjectNode($resolved)) $collect($resolved, '', 0);
        return $result;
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
        $properties = Values::get(Engine::resolveNode($node, $resolver), 'properties');
        if (!$properties instanceof \stdClass) return [];
        $keys = Values::keys($properties);
        $order = Values::get(Engine::annotationsOf($node, $resolver), 'order');
        $first = [];
        foreach (Values::isList($order) ? $order : [] as $key) {
            if (is_string($key) && in_array($key, $keys, true) && !in_array($key, $first, true)) $first[] = $key;
        }
        $rest = array_values(array_diff($keys, $first));
        sort($rest, SORT_STRING);
        return [...$first, ...$rest];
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
     * What a node's rules make a field, or null for a oneOf of shapes.
     *
     * @param mixed $node
     */
    public static function kind($node, Store $resolver, int $depth = 0): ?string
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || $depth > self::MAX_DEPTH) return null;
        if (Values::isList(Values::get($resolved, 'enum')) || Values::has($resolved, 'const') || Engine::isConstList($resolved, $resolver)) {
            return self::isBooleanChoice(self::valuesOf($resolved, $resolver)) ? 'boolean' : 'select';
        }
        if (Values::isList(Values::get($resolved, 'oneOf'))) {
            // A nullable field is what its other branch is.
            $rules = self::nonNullBranch($resolved, $resolver);
            return $rules === null ? null : self::kind($rules, $resolver, $depth + 1);
        }
        switch (Values::get($resolved, 'type')) {
            case 'string':
                $format = Values::get($resolved, 'format');
                return $format === 'date-time' ? 'date-time' : ($format === 'semver' ? 'version' : 'text');
            case 'array':
                return self::kind(Values::get($resolved, 'items'), $resolver, $depth + 1) === 'select' ? 'multiselect' : 'list';
            case 'integer':
            case 'number':
                return 'number';
            case 'boolean':
                return 'boolean';
            default:
                return self::isObjectNode($resolved) ? 'object' : null;
        }
    }
}
