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

    /**
     * The most steps of a path a form name or a field can place a value by, twice what a value can nest
     * through references, so a name a request makes up never runs the stack out.
     */
    public const MAX_STEPS = 256;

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
        if (count($path) === 1 && is_string($path[0]) && self::readsAsKey($path[0])) return $path[0];
        $text = '';
        foreach ($path as $part) {
            $text = is_int($part) ? ($text === '' ? (string) $part : $text.'.'.$part) : self::joinKey($text, (string) $part);
        }
        return $text;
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
                // A key in quotes in brackets is that key, whatever it holds.
                $quoted = $index + 1 < $length && ($path[$index + 1] === '"' || $path[$index + 1] === "'") ? self::readQuoted($path, $index + 1) : null;
                if ($quoted !== null) {
                    $steps[] = new PathStep(PathStep::KEY, $quoted[0]);
                    $index = $quoted[1] + 1;
                    continue;
                }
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

    /**
     * The text of a key quoted in brackets, from the quote at `$start`, and where the bracket after it closes, or null
     * where no bracket follows the closing quote. A backslash escapes the next character, and double quotes read as
     * JSON reads them.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function readQuoted(string $path, int $start): ?array
    {
        $quote = $path[$start];
        $length = strlen($path);
        for ($index = $start + 1; $index < $length; $index++) {
            $character = $path[$index];
            if ($character === '\\') {
                $index++;
                continue;
            }
            if ($character !== $quote) continue;
            if (($path[$index + 1] ?? '') !== ']') return null;
            $inside = substr($path, $start + 1, $index - $start - 1);
            $key = preg_replace('/\\\\(.)/su', '$1', $inside) ?? $inside;
            if ($quote === '"') {
                $decoded = json_decode('"'.$inside.'"');
                // An escape JSON does not know stands for the character after it.
                if (is_string($decoded)) $key = $decoded;
            }
            return [$key, $index + 1];
        }
        return null;
    }

    /** A path with a key after it: by a dot, or quoted in brackets where a path would read the key otherwise. */
    public static function joinKey(string $at, string $key): string
    {
        if (!self::readsAsKey($key)) return $at.'['.json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).']';
        return $at === '' ? $key : $at.'.'.$key;
    }

    /** Two paths as one, the second written from where the first ends, which may start with a bracket. */
    public static function joinPaths(string $at, string $path): string
    {
        if ($at === '' || $path === '') return $at.$path;
        return $path[0] === '[' ? $at.$path : $at.'.'.$path;
    }

    /**
     * A path as a handle writes it, the one writer of paths: keys by dots, each quoted in brackets where a path would
     * read it otherwise, such as `labels["member.joined"]`, indexes by dots, `[]` for every item and `*` for every value.
     *
     * @param array<int, PathStep> $steps
     */
    public static function format(array $steps): string
    {
        $text = '';
        foreach ($steps as $step) {
            if ($step->kind === PathStep::KEY) $text = self::joinKey($text, (string) $step->key);
            elseif ($step->kind === PathStep::INDEX) $text = $text === '' ? (string) $step->index : $text.'.'.$step->index;
            elseif ($step->kind === PathStep::ITEMS) $text .= '[]';
            else $text = $text === '' ? '*' : $text.'.*';
        }
        return $text;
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
     * Whether steps start with the given ones, each the same: the same key, the same index, and [] with [].
     *
     * @param array<int, PathStep> $steps
     * @param array<int, PathStep> $start
     */
    public static function startsWith(array $steps, array $start): bool
    {
        foreach ($start as $at => $step) {
            $other = $steps[$at] ?? null;
            if ($other === null || $other->kind !== $step->kind || $other->key !== $step->key || $other->index !== $step->index) return false;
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
