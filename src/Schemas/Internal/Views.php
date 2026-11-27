<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * What a handle's members describe with an input: rules with every matching mutation applied, at every depth.
 *
 * @internal
 */
final class Views
{
    /**
     * Applies a node's mutations whose conditions match the value at it and the context.
     *
     * @param array<string, mixed> $context
     */
    public static function adjuster(Store $resolver, array $context, string $schema): Closure
    {
        return static function ($node, $value) use ($resolver, $context, $schema) {
            if (!Engine::hasMutations($node)) return $node;
            try {
                return Engine::mutatedRules($node, Engine::matchingMutations($node, $value, $context, $resolver, $schema));
            } catch (\Throwable $error) {
                return $node;
            }
        };
    }

    private static function mapChildren(\stdClass $node, Closure $map): \stdClass
    {
        $copy = clone $node;
        $properties = Values::get($node, 'properties');
        if ($properties instanceof \stdClass) {
            $mapped = new \stdClass();
            foreach (Values::entries($properties) as $key => $child) $mapped->{$key} = $map($child, $key, false);
            $copy->properties = $mapped;
        }
        if (Values::get($node, 'items') instanceof \stdClass) $copy->items = $map($node->items, null, true);
        if (Values::get($node, 'additionalProperties') instanceof \stdClass) $copy->additionalProperties = $map($node->additionalProperties, null, true);
        if (Values::isList(Values::get($node, 'oneOf'))) $copy->oneOf = array_map(static fn($branch) => $map($branch, null, false), $node->oneOf);
        return $copy;
    }

    /**
     * A node's subtree for a value, with the matching mutations applied at every
     * node for the value there. References are inlined, so each use of a schema
     * resolves for its own value. Items and an open object's values resolve for
     * no value, since each is its own.
     *
     * @param mixed $node
     * @param mixed $value
     * @param array<int, string> $seen
     * @return mixed
     */
    public static function resolveTree($node, $value, Closure $adjust, Store $resolver, array $seen = [])
    {
        $current = $adjust($node, $value);
        if (!$current instanceof \stdClass) return $current;

        $key = Values::get($current, 'schema');
        if (!is_string($key)) {
            return self::mapChildren($current, static function ($child, ?string $name, bool $many) use ($value, $adjust, $resolver, $seen) {
                if ($many) {
                    $childValue = null;
                } elseif ($name !== null) {
                    $childValue = $value instanceof \stdClass && property_exists($value, $name) ? $value->{$name} : null;
                } else {
                    $childValue = $value;
                }
                return self::resolveTree($child, $childValue, $adjust, $resolver, $seen);
            });
        }
        $target = in_array($key, $seen, true) ? null : $resolver->resolve($key);
        if ($target === null) return $current;

        $inner = self::resolveTree($target[0], $value, $adjust, $resolver, [...$seen, $key]);
        if (!$inner instanceof \stdClass) return $inner;
        // The reference's own annotations win over the referenced schema's, as they do outside a view.
        $merged = clone $inner;
        $merged->annotations = (object) array_replace(Values::entries(Values::get($inner, 'annotations')), Values::entries(Values::get($current, 'annotations')));
        return $merged;
    }

    /**
     * A copy of values with a value at a path, so the fields around it read as they will.
     *
     * @param mixed $values
     * @param array<int, PathStep> $steps
     * @param mixed $value
     * @return mixed
     */
    public static function place($values, array $steps, $value)
    {
        if ($steps === []) return $value;
        $step = $steps[0];
        $rest = array_slice($steps, 1);
        if ($step->kind === PathStep::KEY) {
            $copy = $values instanceof \stdClass ? clone $values : new \stdClass();
            $key = (string) $step->key;
            $copy->{$key} = self::place(property_exists($copy, $key) ? $copy->{$key} : null, $rest, $value);
            return $copy;
        }
        if ($step->kind === PathStep::INDEX) {
            $list = Values::isList($values) ? $values : [];
            $index = (int) $step->index;
            for ($fill = count($list); $fill < $index; $fill++) $list[] = null;
            $list[$index] = self::place($list[$index] ?? null, $rest, $value);
            return $list;
        }
        return $values;
    }

    /**
     * Calls back with the input paths conditions read, in input and valueFrom, through every group.
     *
     * @param mixed $conditions
     */
    private static function inputsOf($conditions, Closure $found): void
    {
        if (is_string($conditions)) {
            $text = trim($conditions);
            if ($text === '' || strpos('{["', $text[0]) === false) return;
            try {
                $conditions = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                return;
            }
        }
        if (Values::isList($conditions)) {
            foreach ($conditions as $item) self::inputsOf($item, $found);
            return;
        }
        if (!$conditions instanceof \stdClass) return;
        $found(Values::get($conditions, 'input'));
        $source = Values::get($conditions, 'valueFrom');
        if ($source instanceof \stdClass) $found(Values::get($source, 'input'));
        foreach (['and', 'or', 'not'] as $group) self::inputsOf(Values::get($conditions, $group), $found);
    }

    /**
     * The fields, relative to a node, that the conditions of its mutations and
     * issues read, at any depth and through references, as at takes paths.
     *
     * @param mixed $node
     * @return array<int, string>
     */
    public static function readsOf($node, Store $resolver): array
    {
        $reads = [];
        $join = static fn(string $at, string $path): string => $at === '' ? $path : $at.'.'.$path;
        $visit = static function ($current, string $at, array $seen) use (&$visit, &$reads, $join, $resolver): void {
            if (!$current instanceof \stdClass) return;
            foreach (['mutations', 'issues'] as $list) {
                $entries = Values::get($current, $list);
                if (!Values::isList($entries)) continue;
                foreach ($entries as $entry) {
                    self::inputsOf(Values::get($entry, 'conditions'), static function ($path) use (&$reads, $join, $at): void {
                        if (is_string($path) && !in_array($join($at, $path), $reads, true)) $reads[] = $join($at, $path);
                    });
                }
            }
            $key = Values::get($current, 'schema');
            if (is_string($key) && !in_array($key, $seen, true)) {
                $target = $resolver->resolve($key);
                $visit($target[0] ?? null, $at, [...$seen, $key]);
            }
            foreach (Values::entries(Values::get($current, 'properties')) as $name => $child) $visit($child, $join($at, $name), $seen);
            if (Values::has($current, 'items')) $visit($current->items, $at.'[]', $seen);
            if (Values::has($current, 'additionalProperties')) $visit($current->additionalProperties, $join($at, '*'), $seen);
            if (Values::isList(Values::get($current, 'oneOf'))) {
                foreach ($current->oneOf as $branch) $visit($branch, $at, $seen);
            }
        };
        $visit($node, '', []);
        return $reads;
    }
}
