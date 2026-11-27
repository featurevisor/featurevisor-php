<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\Conditions;

/**
 * Values as JSON has them, the way the JavaScript package reads them. Inside
 * the package an object is a stdClass and an array is a list, so an empty
 * object and an empty array stay apart.
 *
 * @internal
 */
final class Values
{
    private const MAX_DEPTH = 256;

    /** Keys whose values are schema nodes, so an empty PHP array there is an empty node. */
    private const NODE_KEYS = ['items' => true, 'additionalProperties' => true];
    /** Keys whose values are objects, so an empty PHP array there is an empty object. */
    private const OBJECT_KEYS = ['annotations' => true, 'messages' => true, 'options' => true];

    public static function absent(): object
    {
        return Conditions::missingValue();
    }

    /** @param mixed $value */
    public static function isNumber($value): bool
    {
        return is_int($value) || is_float($value);
    }

    /** @param mixed $value */
    public static function isFiniteNumber($value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /**
     * A finite number with no fraction, so 2.0 is an integer, as in JavaScript.
     *
     * @param mixed $value
     */
    public static function isInteger($value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    /** @param mixed $value */
    public static function isPrimitive($value): bool
    {
        return $value === null || is_string($value) || is_bool($value) || self::isFiniteNumber($value);
    }

    /** @param mixed $value */
    public static function isList($value): bool
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    /** @param mixed $value */
    public static function isObject($value): bool
    {
        return $value instanceof \stdClass;
    }

    /**
     * An object's entries with string keys, in its order.
     *
     * @param mixed $value
     * @return array<string, mixed>
     */
    public static function entries($value): array
    {
        if (!$value instanceof \stdClass) return [];
        $entries = [];
        foreach (get_object_vars($value) as $key => $item) $entries[(string) $key] = $item;
        return $entries;
    }

    /**
     * An object's keys as strings, in its order.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function keys($value): array
    {
        return $value instanceof \stdClass ? array_map('strval', array_keys(get_object_vars($value))) : [];
    }

    /** @param mixed $node */
    public static function has($node, string $key): bool
    {
        return $node instanceof \stdClass && property_exists($node, $key);
    }

    /**
     * A key of an object, or null.
     *
     * @param mixed $node
     * @return mixed
     */
    public static function get($node, string $key)
    {
        return $node instanceof \stdClass && property_exists($node, $key) ? $node->{$key} : null;
    }

    /**
     * Deep equality of JSON values: arrays item by item, objects key by key in any order, numbers as doubles.
     *
     * @param mixed $first
     * @param mixed $second
     */
    public static function same($first, $second): bool
    {
        if ($first === null || $second === null) return $first === null && $second === null;
        if (is_bool($first)) return is_bool($second) && $first === $second;
        if (self::isNumber($first)) return self::isNumber($second) && (float) $first === (float) $second;
        if (is_string($first)) return is_string($second) && $first === $second;
        if (is_array($first)) {
            if (!is_array($second) || count($first) !== count($second)) return false;
            $first = array_values($first);
            $second = array_values($second);
            foreach ($first as $index => $item) {
                if (!self::same($item, $second[$index])) return false;
            }
            return true;
        }
        if ($first instanceof \stdClass) {
            if (!$second instanceof \stdClass) return false;
            $mine = self::entries($first);
            $other = self::entries($second);
            if (count($mine) !== count($other)) return false;
            foreach ($mine as $key => $item) {
                if (!array_key_exists($key, $other) || !self::same($item, $other[$key])) return false;
            }
            return true;
        }
        return false;
    }

    /**
     * The kind of a value, as an issue names what it received.
     *
     * @param mixed $value
     */
    public static function kindOf($value): string
    {
        if ($value === null) return 'null';
        if (is_bool($value)) return 'boolean';
        if (is_array($value)) return self::isList($value) ? 'array' : 'object';
        if (is_string($value)) return 'string';
        if (is_int($value)) return 'number';
        if (is_float($value)) {
            if (is_finite($value)) return 'number';
            return is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity');
        }
        return is_object($value) ? 'object' : strtolower(gettype($value));
    }

    /**
     * A value in the package's JSON model, read as json_encode writes it: a list
     * is an array, any other PHP array an object, a JsonSerializable what it
     * serializes to, a backed enum its value, and any other object its public
     * properties. An empty PHP array is an array.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plain($value, int $depth = 0)
    {
        if ($depth > self::MAX_DEPTH || $value === null || is_scalar($value)) return $value;
        if (is_array($value)) {
            if (self::isList($value)) {
                return array_map(static fn($item) => self::plain($item, $depth + 1), $value);
            }
            $object = new \stdClass();
            foreach ($value as $key => $item) $object->{(string) $key} = self::plain($item, $depth + 1);
            return $object;
        }
        if ($value instanceof \stdClass) {
            $object = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) $object->{(string) $key} = self::plain($item, $depth + 1);
            return $object;
        }
        if ($value instanceof \JsonSerializable) return self::plain($value->jsonSerialize(), $depth + 1);
        // An enum, from PHP 8.1 on, is what json_encode writes for it: a backed enum's value.
        if (is_object($value) && function_exists('enum_exists') && enum_exists(get_class($value))) {
            $encoded = json_encode($value);
            return $encoded === false ? null : json_decode($encoded);
        }
        if (is_object($value)) {
            $object = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) $object->{(string) $key} = self::plain($item, $depth + 1);
            return $object;
        }
        return $value;
    }

    /**
     * A schema node in the package's JSON model. A datafile given as JSON text
     * already is one. A datafile given as PHP arrays cannot tell an empty object
     * from an empty array, so an empty array where a node or an object belongs
     * is read as one.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function node($value, int $depth = 0)
    {
        if ($depth > self::MAX_DEPTH) return $value;
        if ($value === []) return new \stdClass();
        if (!$value instanceof \stdClass && !(is_array($value) && !self::isList($value))) return self::plain($value, $depth);
        $node = new \stdClass();
        foreach ($value instanceof \stdClass ? get_object_vars($value) : $value as $key => $item) {
            $key = (string) $key;
            if ($key === 'properties') {
                $properties = new \stdClass();
                if ($item instanceof \stdClass || is_array($item)) {
                    foreach ($item instanceof \stdClass ? get_object_vars($item) : $item as $name => $child) {
                        $properties->{(string) $name} = self::node($child, $depth + 1);
                    }
                }
                $node->properties = $item === [] || $item instanceof \stdClass || (is_array($item) && !self::isList($item)) ? $properties : self::plain($item, $depth + 1);
            } elseif (isset(self::NODE_KEYS[$key]) && !is_bool($item)) {
                $node->{$key} = self::node($item, $depth + 1);
            } elseif ($key === 'oneOf' && self::isList($item)) {
                $node->oneOf = array_map(static fn($branch) => self::node($branch, $depth + 1), $item);
            } elseif (isset(self::OBJECT_KEYS[$key])) {
                $node->{$key} = self::objects($item, $depth + 1);
            } else {
                $node->{$key} = self::plain($item, $depth + 1);
            }
        }
        return $node;
    }

    /**
     * Annotations and messages, objects at every depth, with empty arrays as empty objects.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function objects($value, int $depth)
    {
        if ($value === []) return new \stdClass();
        if (!$value instanceof \stdClass && !(is_array($value) && !self::isList($value))) return self::plain($value, $depth);
        $object = new \stdClass();
        foreach ($value instanceof \stdClass ? get_object_vars($value) : $value as $key => $item) {
            $object->{(string) $key} = $depth > self::MAX_DEPTH ? $item : self::objects($item, $depth + 1);
        }
        return $object;
    }

    /**
     * A value with its objects as PHP arrays, the way an application reads params and options.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function native($value)
    {
        if ($value instanceof \stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $key => $item) $result[$key] = self::native($item);
            return $result;
        }
        if (is_array($value)) return array_map([self::class, 'native'], $value);
        return $value;
    }

    /** The length of a string in code points, as the rules count it. */
    public static function length(string $value): int
    {
        if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
        $count = preg_match_all('/./su', $value);
        return $count === false ? strlen($value) : $count;
    }

    /** A number as JavaScript writes it: 2 for 2.0, 0.0001, 1e+21. */
    public static function numberText($value): string
    {
        if (is_int($value)) return (string) $value;
        if (!is_float($value)) return (string) $value;
        if (is_nan($value)) return 'NaN';
        if (is_infinite($value)) return $value > 0 ? 'Infinity' : '-Infinity';
        if ($value == 0.0) return '0';
        // json_encode writes the shortest text that reads back as the same double.
        $text = (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $text, $match) !== 1) return $text;
        $sign = $match[1];
        $digits = $match[2].($match[3] ?? '');
        $point = strlen($match[2]) + (int) ($match[4] ?? 0);
        $trimmed = ltrim($digits, '0');
        $point -= strlen($digits) - strlen($trimmed);
        $digits = rtrim($trimmed, '0');
        $count = strlen($digits);
        if ($count <= $point && $point <= 21) return $sign.$digits.str_repeat('0', $point - $count);
        if (0 < $point && $point <= 21) return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
        if (-6 < $point && $point <= 0) return $sign.'0.'.str_repeat('0', -$point).$digits;
        $exponent = $point - 1;
        $mantissa = $count === 1 ? $digits : $digits[0].'.'.substr($digits, 1);
        return $sign.$mantissa.'e'.($exponent < 0 ? '-' : '+').abs($exponent);
    }

    /**
     * JSON text as JavaScript's JSON.stringify writes it, for messages.
     *
     * @param mixed $value
     */
    public static function stringify($value): string
    {
        if ($value === null) return 'null';
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (is_int($value)) return (string) $value;
        if (is_float($value)) return is_finite($value) ? self::numberText($value) : 'null';
        if (is_string($value)) return self::quote($value);
        if (is_array($value) && self::isList($value)) {
            return '['.implode(',', array_map([self::class, 'stringify'], $value)).']';
        }
        if (is_array($value) || $value instanceof \stdClass) {
            $parts = [];
            foreach (is_array($value) ? $value : get_object_vars($value) as $key => $item) {
                $parts[] = self::quote((string) $key).':'.self::stringify($item);
            }
            return '{'.implode(',', $parts).'}';
        }
        return self::quote(is_object($value) && method_exists($value, '__toString') ? (string) $value : gettype($value));
    }

    public static function quote(string $text): string
    {
        return (string) json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
