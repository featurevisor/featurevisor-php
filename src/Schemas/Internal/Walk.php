<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * A walk through a schema for a value: the value, the step a view starts at, and how each node there is adjusted for it.
 *
 * @internal
 */
final class Walk
{
    /** @var mixed */
    public $value;
    public int $start;
    public Closure $adjust;
    /** Whether it has no values, and only applies the mutations that always do. */
    public bool $open;

    /** @param mixed $value */
    public function __construct($value, int $start, Closure $adjust, bool $open = false)
    {
        $this->value = $value;
        $this->start = $start;
        $this->adjust = $adjust;
        $this->open = $open;
    }
}
