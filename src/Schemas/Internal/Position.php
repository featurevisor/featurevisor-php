<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Where a validator is in the value, and how issues there are worded.
 *
 * @internal
 */
final class Position
{
    /** @var array<int, string|int> */
    public array $path;
    public Lookup $lookup;

    /** @param array<int, string|int> $path */
    public function __construct(array $path, Lookup $lookup)
    {
        $this->path = $path;
        $this->lookup = $lookup;
    }
}
