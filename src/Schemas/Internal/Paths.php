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

    private static function step(string $text): PathStep
    {
        if ($text === '*') return new PathStep(PathStep::VALUES);
        if (preg_match(self::INDEX, $text) === 1) return new PathStep(PathStep::INDEX, null, (int) $text);
        return new PathStep(PathStep::KEY, $text);
    }

    /**
     * A number after a dot or in brackets is an index, so items.0 and items[0] are the same.
     *
     * @return array<int, PathStep>
     */
    public static function parse(string $path): array
    {
        $steps = [];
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
                } elseif ($inside === '*') {
                    $steps[] = new PathStep(PathStep::VALUES);
                } elseif (preg_match(self::INDEX, $inside) === 1) {
                    $steps[] = new PathStep(PathStep::INDEX, null, (int) $inside);
                } else {
                    foreach (['"', "'"] as $quote) if (strncmp($inside, $quote, 1) === 0) $inside = substr($inside, 1);
                    foreach (['"', "'"] as $quote) if (substr($inside, -1) === $quote) $inside = substr($inside, 0, -1);
                    $steps[] = new PathStep(PathStep::KEY, $inside);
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
