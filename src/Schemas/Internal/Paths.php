<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Field paths as form libraries write them: address.city, items.0.name, items[].name, labels.*.
 *
 * @internal
 */
final class Paths
{
    public const INDEX = '/\A(?:0|[1-9][0-9]{0,8})\z/';

    /** A step's text is `*`, an index or a key, read before a bracket's quotes go, so `["0"]` is the key `0`. */
    private static function step(string $text, ?string $name = null): PathStep
    {
        if ($text === '*') return new PathStep(PathStep::VALUES);
        if (preg_match(self::INDEX, $text) === 1) return new PathStep(PathStep::INDEX, null, (int) $text);
        return new PathStep(PathStep::KEY, $name ?? $text);
    }

    /** Whether `parse` reads a key as that one key, so `2fa` does and `2`, `*` and `a.b` do not. */
    public static function readsAsKey(string $key): bool
    {
        return $key !== '' && $key !== '*' && preg_match(self::INDEX, $key) !== 1 && strpbrk($key, '.[]') === false;
    }

    /**
     * An issue's path as a field name with dots, such as items.0.name.
     *
     * @param array<int, string|int> $path
     */
    public static function join(array $path): string
    {
        return implode('.', array_map('strval', $path));
    }

    /**
     * A number after a dot or in brackets is an index, so items.0 and items[0] are the same.
     *
     * @return array<int, PathStep>
     */
    public static function parse(string $path): array
    {
        if (isset(self::$parsed[$path])) return self::$parsed[$path];
        $steps = self::read($path);
        // Paths can come from a request, so what is kept for them is bounded.
        if (count(self::$parsed) >= 512) self::$parsed = [];
        return self::$parsed[$path] = $steps;
    }

    /** @var array<string, array<int, PathStep>> */
    private static array $parsed = [];

    /** @return array<int, PathStep> */
    private static function read(string $path): array
    {
        $steps = [];
        // Without brackets, a path is its keys between dots.
        if (strpos($path, '[') === false) {
            foreach (explode('.', $path) as $part) {
                if ($part !== '') $steps[] = self::step($part);
            }
            return $steps;
        }
        $key = '';
        $index = 0;
        $length = strlen($path);
        while ($index < $length) {
            $character = $path[$index];
            if ($character === '.') {
                if ($key !== '') $steps[] = self::step($key);
                $key = '';
                $index++;
            } elseif ($character === '[') {
                if ($key !== '') $steps[] = self::step($key);
                $key = '';
                $finish = strpos($path, ']', $index);
                $inside = $finish === false ? substr($path, $index + 1) : substr($path, $index + 1, $finish - $index - 1);
                if ($inside === '') {
                    $steps[] = new PathStep(PathStep::ITEMS);
                } else {
                    $name = $inside;
                    // One quote of either kind goes at each end, as /^["']|["']$/g takes them.
                    if ($name[0] === '"' || $name[0] === "'") $name = substr($name, 1);
                    if ($name !== '' && (substr($name, -1) === '"' || substr($name, -1) === "'")) $name = substr($name, 0, -1);
                    $steps[] = self::step($inside, $name);
                }
                $index = $finish === false ? $length : $finish + 1;
            } else {
                $key .= $character;
                $index++;
            }
        }
        if ($key !== '') $steps[] = self::step($key);
        return $steps;
    }

    /** @param array<int, PathStep> $steps */
    public static function format(array $steps): string
    {
        return str_replace('.[]', '[]', implode('.', array_map(static fn(PathStep $step): string => $step->part(), $steps)));
    }

    /**
     * A field's message path: keys, [] for items and * for an open object's values.
     *
     * @return array<int, string>
     */
    public static function messagePath(string $field): array
    {
        return array_map(static function (PathStep $step): string {
            if ($step->kind === PathStep::KEY) return (string) $step->key;
            return $step->kind === PathStep::VALUES ? '*' : '[]';
        }, self::parse($field));
    }

    /**
     * @param array<int, string|int> $inner
     * @param array<int, string|int> $outer
     */
    public static function isAtOrInside(array $inner, array $outer): bool
    {
        if (count($inner) < count($outer)) return false;
        foreach ($outer as $index => $part) {
            if ((string) $inner[$index] !== (string) $part) return false;
        }
        return true;
    }

    /**
     * @param array<int, string|int> $path
     * @param array<int, PathStep> $steps
     */
    public static function matchesSteps(array $path, array $steps): bool
    {
        if (count($path) < count($steps)) return false;
        foreach ($steps as $index => $step) {
            if ($step->kind === PathStep::INDEX && (string) $path[$index] !== (string) $step->index) return false;
            if ($step->kind === PathStep::KEY && (string) $path[$index] !== $step->key) return false;
        }
        return true;
    }

    /**
     * @param array<int, string|int> $path
     * @return array<int, PathStep>
     */
    public static function stepsOf(array $path): array
    {
        return array_map(static fn($part): PathStep => is_int($part)
            ? new PathStep(PathStep::INDEX, null, $part)
            : new PathStep(PathStep::KEY, (string) $part), $path);
    }
}
