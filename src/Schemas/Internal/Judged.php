<?php

namespace Featurevisor\Schemas\Internal;

/**
 * What validating the fields of a view needs of its own values, worked out once while each field is
 * validated with the value the view holds for it, as a form's are, and kept for the context the rules
 * were answered with.
 *
 * @internal
 */
final class Judged
{
    /** @var array<string, mixed> */
    public array $context;
    /** @var mixed The values as validating reads them. */
    public $values;
    /** Where the issue entries report in them, once a field has asked. */
    public ?PathTree $entries = null;
    /** @var array{0: mixed}|null The values as checks get them, once one has run. */
    public ?array $native = null;

    /**
     * @param array<string, mixed> $context
     * @param mixed $values
     */
    public function __construct(array $context, $values)
    {
        $this->context = $context;
        $this->values = $values;
    }
}
