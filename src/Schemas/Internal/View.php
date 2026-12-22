<?php

namespace Featurevisor\Schemas\Internal;

/**
 * A handle's input: the values a form has so far, a context, and the step the view starts at.
 *
 * @internal
 */
final class View
{
    /** @var mixed */
    public $values;
    /** @var array<string, mixed> */
    public array $context;
    public int $start;
    /** What every handle of the view shares, until the datafile or the context changes. */
    public ?ViewShared $shared = null;

    /**
     * @param mixed $values
     * @param array<string, mixed> $context
     */
    public function __construct($values, array $context, int $start)
    {
        $this->values = $values;
        $this->context = $context;
        $this->start = $start;
    }
}
