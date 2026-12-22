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

    private static ?object $absent = null;
    /** How deep two values are compared, and `textOf` reads one. */
    public const MAX_TEXT_DEPTH = 1024;

    /** Keys whose values are schema nodes, so an empty PHP array there is an empty node. */
    private const NODE_KEYS = ['items' => true, 'additionalProperties' => true];
    /** Keys whose values are objects, so an empty PHP array there is an empty object. */
    private const OBJECT_KEYS = ['annotations' => true, 'messages' => true, 'options' => true];

    public static function absent(): object
    {
        return self::$absent ??= Conditions::missingValue();
    }

    /**
     * A key of an object, or the absent marker for a value that is no object or lacks it.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function child($value, string $key)
    {
        return $value instanceof \stdClass && property_exists($value, $key) ? $value->{$key} : self::absent();
    }

    /**
     * A new object with each source's entries in turn, a later one over an earlier. Anything but an object adds nothing.
     *
     * @param mixed ...$sources
     */
    public static function assign(...$sources): \stdClass
    {
        $object = new \stdClass();
        foreach ($sources as $source) {
            if (!$source instanceof \stdClass) continue;
            foreach (get_object_vars($source) as $key => $item) $object->{(string) $key} = $item;
        }
        return $object;
    }

    /** White space as `\s` reads it in JavaScript: the set the contract names, which no language's own trim matches. */
    private const SPACE = '[\x{9}-\x{D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    /** Text without the white space around it. */
    public static function trim(string $text): string
    {
        // Most text starts and ends with what is no white space, and nothing past ASCII needs the set.
        if ($text === '' || (self::plainEdge($text[0]) && self::plainEdge($text[strlen($text) - 1]))) return $text;
        return preg_replace('/\A'.self::SPACE.'+|'.self::SPACE.'+\z/u', '', $text) ?? $text;
    }

    /** Whether a byte is ASCII and no white space, so text that starts or ends with it has none there. */
    private static function plainEdge(string $byte): bool
    {
        return $byte > ' ' && $byte < "\x7f";
    }

    /** Whether text is empty or all white space. */
    public static function isBlankText(string $text): bool
    {
        if ($text === '') return true;
        if (self::plainEdge($text[0])) return false;
        return preg_match('/\A'.self::SPACE.'*\z/u', $text) === 1;
    }

    /**
     * Whether a value says nothing was entered: null, NaN, or text that is empty or all white space.
     *
     * @param mixed $value
     */
    public static function isBlank($value): bool
    {
        if (is_string($value)) return $value === '' || (!self::plainEdge($value[0]) && self::isBlankText($value));
        return $value === null || (is_float($value) && is_nan($value));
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
        if (!is_array($value)) return false;
        if (function_exists('array_is_list')) return array_is_list($value);
        $next = 0;
        foreach ($value as $key => $item) {
            if ($key !== $next++) return false;
        }
        return true;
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
        return $node instanceof \stdClass ? ($node->{$key} ?? null) : null;
    }

    /**
     * Deep equality of JSON values: arrays item by item, objects key by key in any order, numbers as doubles.
     *
     * @param mixed $first
     * @param mixed $second
     */
    public static function same($first, $second, int $depth = 0): bool
    {
        if ($first === null || $second === null) return $first === null && $second === null;
        if (is_bool($first)) return is_bool($second) && $first === $second;
        if (self::isNumber($first)) return self::isNumber($second) && (float) $first === (float) $second;
        if (is_string($first)) return is_string($second) && $first === $second;
        if (is_array($first)) {
            if (!is_array($second) || count($first) !== count($second)) return false;
            $first = array_values($first);
            $second = array_values($second);
            // Deeper than any schema reads, two values are the same, so a hostile one cannot run the stack out.
            if ($depth > self::MAX_TEXT_DEPTH) return true;
            foreach ($first as $index => $item) {
                if (!self::same($item, $second[$index], $depth + 1)) return false;
            }
            return true;
        }
        if ($first instanceof \stdClass) {
            if (!$second instanceof \stdClass) return false;
            $mine = self::entries($first);
            $other = self::entries($second);
            if (count($mine) !== count($other)) return false;
            if ($depth > self::MAX_TEXT_DEPTH) return true;
            foreach ($mine as $key => $item) {
                if (!array_key_exists($key, $other) || !self::same($item, $other[$key], $depth + 1)) return false;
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
        if ($value instanceof \stdClass) return 'object';
        if (!is_object($value)) return strtolower(gettype($value));
        // An object that is not one as JSON has them is named by its class.
        $class = new \ReflectionClass($value);
        return $class->isAnonymous() ? 'object' : strtolower($class->getShortName());
    }

    /**
     * A key as a property name. PHP refuses one that starts with NUL, so such a key, which no schema has,
     * is kept under a name that starts with SOH and then the key, and so is still one the schema lacks.
     *
     * @param int|string $key
     */
    public static function name($key): string
    {
        $name = (string) $key;
        return $name !== '' && $name[0] === "\0" ? "\x01".$name : $name;
    }

    /**
     * A value in the package's JSON model, read as json_encode writes it: a list
     * is an array, any other PHP array an object, a JsonSerializable what it
     * serializes to, a backed enum its value, a Traversable the array of what it
     * yields, and any other object its public properties. One with none stays as
     * it is, so `type` refuses it rather than reading an empty object. An empty
     * PHP array is an array.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function plain($value, int $depth = 0)
    {
        if ($value === null || is_scalar($value) || $depth > self::MAX_DEPTH) return $value;
        if (is_array($value)) {
            if (self::isList($value)) {
                // A list of scalars is shared as it is, and only an item that holds more is made again.
                foreach ($value as $index => $item) {
                    if ($item !== null && !is_scalar($item)) $value[$index] = self::plain($item, $depth + 1);
                }
                return $value;
            }
            $object = new \stdClass();
            foreach ($value as $key => $item) {
                // As name() does, inlined, since every key of every value passes here.
                $name = (string) $key;
                if ($name !== '' && $name[0] === "\0") $name = "\x01".$name;
                $object->{$name} = $item === null || is_scalar($item) ? $item : self::plain($item, $depth + 1);
            }
            return $object;
        }
        if ($value instanceof \stdClass) {
            $object = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $name = (string) $key;
                if ($name !== '' && $name[0] === "\0") $name = "\x01".$name;
                $object->{$name} = self::plain($item, $depth + 1);
            }
            return $object;
        }
        if ($value instanceof \JsonSerializable) return self::plain($value->jsonSerialize(), $depth + 1);
        // An enum, from PHP 8.1 on, is what json_encode writes for it: a backed enum's value.
        if (is_object($value) && function_exists('enum_exists') && enum_exists(get_class($value))) {
            $encoded = json_encode($value);
            return $encoded === false ? null : json_decode($encoded);
        }
        if ($value instanceof \Traversable) {
            // One that cannot be read, such as a generator already run, is refused as it is.
            try {
                $items = iterator_to_array($value);
            } catch (\Throwable $error) {
                return $value;
            }
            return self::plain($items, $depth + 1);
        }
        if (is_object($value)) {
            $properties = get_object_vars($value);
            if ($properties === []) return $value;
            $object = new \stdClass();
            foreach ($properties as $key => $item) {
                $name = (string) $key;
                if ($name !== '' && $name[0] === "\0") $name = "\x01".$name;
                $object->{$name} = self::plain($item, $depth + 1);
            }
            return $object;
        }
        return $value;
    }

    /**
     * What names a value among others under one node: an object by itself, any other value by what it is.
     *
     * @param mixed $value
     */
    public static function nameOf($value): string
    {
        if (is_object($value)) return 'o'.spl_object_id($value);
        if (is_array($value)) return self::arrayKey($value);
        return gettype($value).':'.(is_float($value) && is_nan($value) ? 'nan' : var_export($value, true));
    }

    /**
     * What names an array among others, by what it holds. One that holds what PHP cannot write, such
     * as a closure the rules refuse, is named by nothing else.
     *
     * @param array<array-key, mixed> $value
     */
    public static function arrayKey(array $value): string
    {
        static $unnamed = 0;
        try {
            return 'a'.md5(serialize($value));
        } catch (\Throwable $error) {
            return 'u'.(++$unnamed);
        }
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
    public static function native($value, int $depth = 0)
    {
        // Deeper than any schema reads, a value stays as it is, so a hostile one cannot run the stack out.
        if ($depth > self::MAX_TEXT_DEPTH) return $value;
        if ($value instanceof \stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $key => $item) $result[$key] = self::native($item, $depth + 1);
            return $result;
        }
        if (is_array($value)) {
            // Only what holds more is converted, so a list of plain values is handed on as it is.
            foreach ($value as $key => $item) {
                if (is_array($item) || is_object($item)) $value[$key] = self::native($item, $depth + 1);
            }
            return $value;
        }
        return $value;
    }

    /**
     * What validating, a view and a form give back: arrays and lists. An object an array would turn into
     * a list, an empty one or one whose keys count from 0, is kept as an object, so what encodes as
     * JSON says what the schema says.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function result($value, int $depth = 0)
    {
        if ($depth > self::MAX_TEXT_DEPTH) return $value;
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);
            $result = [];
            foreach ($vars as $key => $item) $result[$key] = self::result($item, $depth + 1);
            return self::isList($result) ? (object) $result : $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) $result[$key] = self::result($item, $depth + 1);
            return $result;
        }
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

    /**
     * A value as text that two values share when `same` calls them the same, so a repeat in a long list is
     * found in one pass over it.
     *
     * @param mixed $value
     */
    public static function textOf($value, int $depth = 0): string
    {
        if ($depth > self::MAX_TEXT_DEPTH) return '…';
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) $parts[] = self::textOf($item, $depth + 1);
            return '['.implode(',', $parts).']';
        }
        if ($value instanceof \stdClass) {
            $entries = self::entries($value);
            ksort($entries, SORT_STRING);
            $parts = [];
            foreach ($entries as $key => $item) $parts[] = self::quote((string) $key).':'.self::textOf($item, $depth + 1);
            return '{'.implode(',', $parts).'}';
        }
        // Text that is no UTF-8 is told apart by its bytes, so two such texts never read as one.
        if (is_string($value)) return preg_match('//u', $value) === 1 ? self::quote($value) : '!'.bin2hex($value);
        if (is_int($value) || is_float($value)) return self::numberText((float) $value);
        // An object the rules refuse is like no other.
        if (is_object($value)) return 'o'.spl_object_id($value);
        return $value === null ? 'null' : ($value ? 'true' : 'false');
    }

    /**
     * Whether two scalars are the same value, numbers as doubles, so a keyword's constants can be told apart.
     *
     * @param mixed $first
     * @param mixed $second
     */
    public static function sameScalar($first, $second): bool
    {
        if (self::isNumber($first) && self::isNumber($second)) return (float) $first === (float) $second;
        return $first === $second;
    }
}
