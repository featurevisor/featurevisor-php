<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Paths by their steps, which says whether any of them sits at or inside a place without looking at
 * each, since a long list can have as many issues as it has places to ask about.
 *
 * @internal
 */
final class PathTree
{
    /** @var array<array-key, mixed> Each step's key, holding the steps under it. */
    private array $root = [];
    private bool $any = false;

    /** @param array<int, string|int> $path */
    public function add(array $path): void
    {
        $this->any = true;
        $part = &$this->root;
        foreach ($path as $step) {
            if (!isset($part[$step])) $part[$step] = [];
            $part = &$part[$step];
        }
    }

    /**
     * Whether a path added is `$path`, or one inside it.
     *
     * @param array<int, string|int> $path
     */
    public function reaches(array $path): bool
    {
        $part = $this->root;
        foreach ($path as $step) {
            if (!isset($part[$step])) return false;
            $part = $part[$step];
        }
        return $this->any;
    }
}
