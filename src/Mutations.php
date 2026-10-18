<?php

namespace Featurevisor;

final class Mutations
{
    private const MAX_SAFE_INTEGER = 9007199254740991;
    private const DANGEROUS_KEYS = ['__proto__', 'prototype', 'constructor'];
    private const OPERATIONS = [
        'set',
        'append',
        'prepend',
        'appendUnique',
        'removeValue',
        'before',
        'after',
        'remove',
    ];

    /** @param mixed $value */
    private static function isPrimitive($value): bool
    {
        return $value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value);
    }

    /** @param mixed $left @param mixed $right */
    private static function primitiveEquals($left, $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        return $left === $right;
    }

    /** @param mixed $value */
    private static function arrayIndex($value): ?int
    {
        if (!is_int($value) && !is_float($value)) return null;
        if (is_float($value) && !is_finite($value)) return null;
        if ($value < 0 || $value > self::MAX_SAFE_INTEGER || floor((float) $value) !== (float) $value) return null;
        return (int) $value;
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /** @param mixed $part @return array{property:string,values:array<mixed>}|null */
    private static function selector($part): ?array
    {
        if (!is_array($part) || !isset($part['select']) || !is_array($part['select'])) {
            return null;
        }
        $select = $part['select'];
        if (!array_key_exists('property', $select) || !is_string($select['property']) || !isset($select['values']) || !is_array($select['values'])) {
            return null;
        }
        foreach ($select['values'] as $value) {
            if (!self::isPrimitive($value)) return null;
        }

        return $select;
    }

    /** @param mixed $operation */
    private static function validateOperation($operation): void
    {
        if (!is_array($operation) || !isset($operation['op']) || !is_string($operation['op']) || !array_key_exists('path', $operation)) {
            throw new \RuntimeException('Invalid variable mutation operation');
        }
        if (!in_array($operation['op'], self::OPERATIONS, true)) {
            throw new \RuntimeException('Invalid variable mutation operation');
        }
        if ($operation['op'] !== 'remove' && !array_key_exists('value', $operation)) {
            throw new \RuntimeException('Variable mutation operation requires a value');
        }
        if (in_array($operation['op'], ['appendUnique', 'removeValue'], true)) {
            $value = $operation['value'] ?? null;
            if (!self::isPrimitive($value) || ((is_int($value) || is_float($value)) && !is_finite((float) $value))) {
                throw new \RuntimeException('Variable mutation operation requires a primitive value');
            }
        }
        if (!is_array($operation['path'])) {
            throw new \RuntimeException('Invalid variable mutation path');
        }
        foreach ($operation['path'] as $part) {
            $key = null;
            if (is_string($part)) {
                $key = $part;
            } elseif (self::arrayIndex($part) !== null) {
                continue;
            } else {
                $selector = self::selector($part);
                if ($selector === null) throw new \RuntimeException('Invalid variable mutation path');
                $key = $selector['property'];
            }
            if (in_array($key, self::DANGEROUS_KEYS, true)) {
                throw new \RuntimeException('Unsafe variable mutation key');
            }
        }
    }

    /** @param mixed $candidate @return array{0:bool,1:mixed} */
    private static function objectProperty($candidate, string $property): array
    {
        if ($candidate instanceof \stdClass) {
            return property_exists($candidate, $property)
                ? [true, $candidate->{$property}]
                : [false, null];
        }
        if (is_array($candidate) && !self::isList($candidate) && array_key_exists($property, $candidate)) {
            return [true, $candidate[$property]];
        }
        return [false, null];
    }

    /** @param array<mixed> $value @param array{property:string,values:array<mixed>} $selector */
    private static function selectedIndex(array $value, array $selector): int
    {
        foreach ($value as $index => $candidate) {
            [$present, $propertyValue] = self::objectProperty($candidate, $selector['property']);
            if (!$present || !self::isPrimitive($propertyValue)) continue;
            foreach ($selector['values'] as $expected) {
                if (self::primitiveEquals($propertyValue, $expected)) return (int) $index;
            }
        }

        return -1;
    }

    /** @param mixed $container @param mixed $part @return string|int */
    private static function pathKey($container, $part)
    {
        if (is_string($part)) {
            if ($container instanceof \stdClass) return $part;
            if (!is_array($container) || self::isList($container)) {
                throw new \RuntimeException('Variable mutation expected an object');
            }
            return $part;
        }
        if (!is_array($container) || !self::isList($container)) {
            throw new \RuntimeException('Variable mutation expected an array');
        }
        $index = self::arrayIndex($part);
        if ($index !== null) return $index;
        $selector = self::selector($part);
        if ($selector === null) throw new \RuntimeException('Invalid variable mutation path');
        return self::selectedIndex($container, $selector);
    }

    /** @param mixed $container @param string|int $key */
    private static function has($container, $key): bool
    {
        if ($container instanceof \stdClass) return is_string($key) && property_exists($container, $key);
        if (!is_array($container)) return false;
        return is_int($key)
            ? $key >= 0 && $key < count($container)
            : array_key_exists($key, $container);
    }

    /** @param mixed $container @param string|int $key @return mixed */
    private static function get($container, $key)
    {
        return $container instanceof \stdClass ? $container->{$key} : $container[$key];
    }

    /** @param mixed $container @param string|int $key @param mixed $item @return mixed */
    private static function put($container, $key, $item)
    {
        if ($container instanceof \stdClass) {
            $copy = clone $container;
            $copy->{$key} = $item;
            return $copy;
        }
        if (is_int($key) && $key === count($container)) {
            $container[] = $item;
        } else {
            $container[$key] = $item;
        }
        return $container;
    }

    /** @param mixed $container @param string|int $key @return mixed */
    private static function removeAt($container, $key)
    {
        if ($container instanceof \stdClass) {
            $copy = clone $container;
            unset($copy->{$key});
            return $copy;
        }
        if (is_int($key)) {
            array_splice($container, $key, 1);
        } else {
            unset($container[$key]);
        }
        return $container;
    }

    /** @param array<mixed> $array @param mixed $item @return array<mixed> */
    private static function updateArray(array $array, string $op, $item): array
    {
        if ($op === 'removeValue') {
            $found = false;
            $next = [];
            foreach ($array as $value) {
                if (self::primitiveEquals($value, $item)) {
                    $found = true;
                } else {
                    $next[] = $value;
                }
            }
            return $found ? $next : $array;
        }
        if ($op === 'appendUnique') {
            foreach ($array as $value) {
                if (self::primitiveEquals($value, $item)) return $array;
            }
        }
        $item = Helpers::copyValue($item);
        if ($op === 'prepend') {
            array_unshift($array, $item);
        } else {
            $array[] = $item;
        }
        return $array;
    }

    /** @param mixed $value @param array<string,mixed> $operation @return mixed */
    private static function updateAtPath($value, array $operation, int $offset)
    {
        $path = $operation['path'];
        $op = $operation['op'];
        if ($offset === count($path)) {
            if ($op === 'set') return Helpers::copyValue($operation['value']);
            if ($op === 'remove') throw new \RuntimeException('Cannot remove the root variable value');
            if ($op === 'before' || $op === 'after') {
                throw new \RuntimeException('Variable mutation before/after requires an array element path');
            }
            if ($value === null) return $value;
            if (!is_array($value) || !self::isList($value)) {
                throw new \RuntimeException('Variable mutation expected an array');
            }
            return self::updateArray($value, $op, $operation['value']);
        }

        if ($value === null) return $value;
        $part = $path[$offset];
        if (($op === 'before' || $op === 'after') && $offset === count($path) - 1 && is_string($part)) {
            throw new \RuntimeException('Variable mutation before/after requires an array element path');
        }
        $key = self::pathKey($value, $part);
        $found = self::has($value, $key);

        if ($offset < count($path) - 1) {
            if (!$found || self::get($value, $key) === null) return $value;
            return self::put(
                $value,
                $key,
                self::updateAtPath(self::get($value, $key), $operation, $offset + 1)
            );
        }

        if ($op === 'remove') {
            return $found ? self::removeAt($value, $key) : $value;
        }

        $item = $operation['value'];
        if ($op === 'set') {
            if (is_int($key) && ($key < 0 || $key > count($value))) return $value;
            return self::put($value, $key, Helpers::copyValue($item));
        }
        if ($op === 'before' || $op === 'after') {
            if (!$found || !is_array($value)) return $value;
            array_splice($value, $key + ($op === 'after' ? 1 : 0), 0, [Helpers::copyValue($item)]);
            return $value;
        }

        $current = $found ? self::get($value, $key) : null;
        if ($current === null && is_int($key)) return $value;
        if ($current === null && $op === 'removeValue') return $value;
        if ($current !== null && (!is_array($current) || !self::isList($current))) {
            throw new \RuntimeException('Variable mutation expected an array');
        }
        return self::put($value, $key, self::updateArray($current ?? [], $op, $item));
    }

    /** @param mixed $value @param mixed $operations @return mixed */
    public static function apply($value, $operations)
    {
        if (!is_array($operations)) throw new \RuntimeException('Invalid variable mutation operations');
        foreach ($operations as $operation) {
            self::validateOperation($operation);
            $value = self::updateAtPath($value, $operation, 0);
        }
        return $value;
    }
}
