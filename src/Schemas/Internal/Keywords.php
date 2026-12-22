<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Limits and choices a schema reads when it validates rather than holds: an
 * attribute, a variable or a table's entry, in place of a bound, a length, a
 * count or an enum.
 *
 * @internal
 */
final class Keywords
{
    /** The keywords whose value a schema can read when it validates, rather than hold. */
    public const READ = [
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minLength', 'maxLength', 'minItems', 'maxItems', 'enum',
    ];
    /** Those that hold a value and cannot read one in this release. */
    private const FIXED = ['multipleOf', 'pattern', 'uniqueItems', 'type'];
    /** Every keyword a read can sit in, or a release that does not read it refuses. */
    public const READABLE = [
        'minimum' => true, 'maximum' => true, 'exclusiveMinimum' => true, 'exclusiveMaximum' => true, 'minLength' => true,
        'maxLength' => true, 'minItems' => true, 'maxItems' => true, 'enum' => true, 'multipleOf' => true, 'pattern' => true,
        'uniqueItems' => true, 'type' => true,
    ];
    private const SOURCE_KEYS = ['attribute', 'variable', 'feature', 'path', 'lookup', 'key', 'ifMissing'];
    /** What a source outside the schema is named by. */
    private const SOURCE_FIELDS = ['attribute', 'variable', 'feature', 'path'];

    /** Whether a keyword's value is a read, since no keyword that can be one holds a map otherwise. */
    public static function isRead($value): bool
    {
        return $value instanceof \stdClass;
    }

    /**
     * The keywords of a node that read their value.
     *
     * @return array<int, string>
     */
    public static function readKeywords(\stdClass $node): array
    {
        $names = [];
        foreach (self::READ as $keyword) {
            if (($node->{$keyword} ?? null) instanceof \stdClass) $names[] = $keyword;
        }
        return $names;
    }

    /** Whether an annotation's default is a read: a map that names one, on a field that is no object. */
    public static function isDefaultRead(\stdClass $node): bool
    {
        $value = Values::get(Values::get($node, 'annotations'), 'default');
        if (!$value instanceof \stdClass || Values::get($node, 'type') === 'object') return false;
        foreach (Values::keys($value) as $key) {
            if (!in_array($key, self::SOURCE_KEYS, true)) return false;
        }
        return Values::has($value, 'attribute') || Values::has($value, 'variable') || Values::has($value, 'lookup');
    }

    /**
     * What a lookup's table or key holds that this release does not know, or null: a source, or the one
     * thing only it can be, a `table` or an `input`.
     *
     * @param mixed $part
     */
    private static function unsupportedPart($part, string $own): ?string
    {
        if (!$part instanceof \stdClass) return '';
        foreach (Values::keys($part) as $key) {
            if ($key !== $own && !in_array($key, self::SOURCE_FIELDS, true)) return '.'.$key;
        }
        return Values::has($part, 'attribute') || Values::has($part, 'variable') || Values::has($part, $own) ? null : '';
    }

    /**
     * The part of a node's reads this release does not know, as a keyword's path, such as
     * `maximum.sum`, or null. A source, or a way to treat a missing one, from a newer release
     * fails closed, as a newer keyword does.
     */
    public static function unsupportedRead(\stdClass $node): ?string
    {
        foreach (self::FIXED as $keyword) {
            if (self::isRead(Values::get($node, $keyword))) return $keyword;
        }
        foreach (self::readKeywords($node) as $keyword) {
            $source = $node->{$keyword};
            foreach (Values::keys($source) as $key) {
                if (!in_array($key, self::SOURCE_KEYS, true)) return $keyword.'.'.$key;
            }
            if (Values::has($source, 'lookup')) {
                $table = self::unsupportedPart($source->lookup, 'table');
                if ($table !== null) return $keyword.'.lookup'.$table;
                $key = self::unsupportedPart(Values::get($source, 'key'), 'input');
                if ($key !== null) return $keyword.'.key'.$key;
            } elseif (!Values::has($source, 'attribute') && !Values::has($source, 'variable')) {
                return $keyword;
            }
            $missing = Values::get($source, 'ifMissing');
            if (Values::has($source, 'ifMissing') && $missing !== 'fail' && $missing !== 'skip'
                && !($missing instanceof \stdClass && Values::has($missing, 'value'))) {
                return $keyword.'.ifMissing';
            }
        }
        return null;
    }

    /**
     * The value at a dot path inside a value, through own keys only, for `input` leaves and reads, or
     * the absent marker. A list's own keys are its indexes and its length, as JavaScript reads items.0.name.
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
            } elseif (is_array($current) && Values::isList($current)) {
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

    /**
     * What a source gives: an input of the object around the field, an entry of a table by a key of
     * any kind, or what the SDK reads. The absent marker without a value.
     *
     * @param callable(\stdClass): mixed $read
     * @param mixed $around
     * @return mixed
     */
    public static function readSource(\stdClass $source, callable $read, $around)
    {
        $absent = Values::absent();
        $input = Values::get($source, 'input');
        if (is_string($input)) return self::readInput($around, $input);
        $lookup = Values::get($source, 'lookup');
        if (!$lookup instanceof \stdClass) return self::fromSdk($source, $read);
        $keySource = Values::get($source, 'key');
        $key = $keySource instanceof \stdClass ? self::readSource($keySource, $read, $around) : $absent;
        if (!is_string($key) && !is_bool($key) && !Values::isNumber($key)) return $absent;
        $table = Values::get($lookup, 'table');
        $table = $table instanceof \stdClass ? $table : self::fromSdk($lookup, $read);
        if (!$table instanceof \stdClass) return $absent;
        $name = is_bool($key) ? ($key ? 'true' : 'false') : (is_string($key) ? $key : Values::numberText($key));
        return Values::child($table, $name);
    }

    /**
     * What the SDK reads for a source, in the JSON model the package works in.
     *
     * @param callable(\stdClass): mixed $read
     * @return mixed
     */
    private static function fromSdk(\stdClass $source, callable $read)
    {
        $found = $read($source);
        return $found === Values::absent() ? $found : Values::plain($found);
    }

    /**
     * The fields of the object around a field that a source reads, through a lookup's key.
     *
     * @param mixed $source
     */
    public static function inputsOfSource($source, callable $found): void
    {
        // A lookup's key nests no deeper than the schema writes it, and lint refuses what a build would carry.
        for ($depth = 0; $source instanceof \stdClass && $depth < Engine::MAX_REFERENCE_DEPTH; $depth++) {
            $input = Values::get($source, 'input');
            if (is_string($input)) $found($input);
            $source = Values::get($source, 'key');
        }
    }

    /** A source in words, for a diagnostic. */
    private static function describe(\stdClass $source): string
    {
        $name = static fn($value): string => Values::stringify($value);
        $lookup = Values::get($source, 'lookup');
        if ($lookup instanceof \stdClass) {
            $table = Values::get($lookup, 'table') instanceof \stdClass ? 'a table' : self::describe($lookup);
            $key = Values::get($source, 'key');
            return 'the entry of '.$table.' for '.($key instanceof \stdClass ? self::describe($key) : 'no key');
        }
        if (Values::has($source, 'input')) return 'input '.$name($source->input);
        if (Values::has($source, 'attribute')) return 'attribute '.$name($source->attribute);
        return Values::has($source, 'feature')
            ? 'variable '.$name(Values::get($source, 'variable')).' of feature '.$name($source->feature)
            : 'variable '.$name(Values::get($source, 'variable'));
    }

    /** Whether a value that was read can be a keyword's: a finite bound, a whole length or count, or a list. */
    private static function fits(string $keyword, $value): bool
    {
        if ($keyword === 'enum') return is_array($value) && Values::isList($value);
        if (!Values::isFiniteNumber($value)) return false;
        return str_ends_with($keyword, 'imum') || (Values::isInteger($value) && $value >= 0);
    }

    /**
     * A node's keywords with each read answered. It stops at the first read with no value the
     * keyword can use, unless the read says to skip the keyword or what to use instead. Null counts
     * as no value, since no keyword takes it.
     *
     * @param array<int, string> $names
     * @param mixed $around
     * @return array{rules: \stdClass, problem?: array{code: string, keyword: string, read: string}, skipped?: array<int, array{keyword: string, read: string}>}
     */
    public static function resolve(\stdClass $node, array $names, callable $read, $around): array
    {
        $absent = Values::absent();
        $rules = clone $node;
        $resolved = ['rules' => $rules];
        foreach ($names as $keyword) {
            $source = $node->{$keyword};
            $value = self::readSource($source, $read, $around);
            if ($value === $absent || $value === null) {
                $missing = Values::get($source, 'ifMissing');
                // A form not filled in yet has no value for a field a lookup is keyed by, which is no fault of the
                // schema's, so the limit waits for it, as an entry waits, and says nothing. A value `ifMissing` gives is
                // what the author said to use without one.
                if (!$missing instanceof \stdClass && self::waitsForKey($source, $around)) {
                    unset($rules->{$keyword});
                    continue;
                }
                if ($missing === 'skip') {
                    $resolved['skipped'][] = ['keyword' => $keyword, 'read' => self::describe($source)];
                    unset($rules->{$keyword});
                    continue;
                }
                if (!$missing instanceof \stdClass) {
                    $resolved['problem'] = ['code' => 'schema_read_missing', 'keyword' => $keyword, 'read' => self::describe($source)];
                    return $resolved;
                }
                $value = Values::get($missing, 'value');
            }
            if (!self::fits($keyword, $value)) {
                $resolved['problem'] = ['code' => 'schema_read_invalid', 'keyword' => $keyword, 'read' => self::describe($source)];
                return $resolved;
            }
            $rules->{$keyword} = $value;
        }
        return $resolved;
    }

    /**
     * Whether a source is a lookup keyed by a field of the object around, which has no value yet.
     *
     * @param mixed $around
     */
    private static function waitsForKey(\stdClass $source, $around): bool
    {
        $lookup = $source->lookup ?? null;
        $key = $source->key ?? null;
        if (!$lookup instanceof \stdClass || !$key instanceof \stdClass || !is_string($key->input ?? null)) return false;
        $value = self::readInput($around, $key->input);
        return $value === Values::absent() || $value === null;
    }

    /**
     * A node as a form reads it: each keyword with its value, and without the ones whose value is
     * missing or does not fit, which validating reports. An annotation's default that is read is
     * answered too, or left out.
     *
     * @param mixed $around
     */
    public static function describeNode(\stdClass $node, callable $read, $around): \stdClass
    {
        $described = $node;
        foreach (self::readKeywords($node) as $keyword) {
            $found = self::resolve($node, [$keyword], $read, $around);
            if ($described === $node) $described = clone $node;
            if (isset($found['problem']) || !property_exists($found['rules'], $keyword)) unset($described->{$keyword});
            else $described->{$keyword} = $found['rules']->{$keyword};
        }
        if (self::isDefaultRead($node)) {
            $annotations = clone $node->annotations;
            $source = $annotations->default;
            $value = self::readSource($source, $read, $around);
            $missing = Values::get($source, 'ifMissing');
            if (($value === Values::absent() || $value === null) && $missing instanceof \stdClass) $value = Values::get($missing, 'value');
            if ($value === Values::absent() || $value === null) unset($annotations->default);
            else $annotations->default = $value;
            $described = Values::assign($described, (object) ['annotations' => $annotations]);
        }
        return $described;
    }
}
