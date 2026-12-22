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
    /** @var mixed The object the field sits in, whose fields a lookup's key can read. */
    public $around;

    /**
     * @param array<int, string|int> $path
     * @param mixed $around
     */
    public function __construct(array $path, Lookup $lookup, $around = null)
    {
        $this->path = $path;
        $this->lookup = $lookup;
        $this->around = $around;
    }
}
