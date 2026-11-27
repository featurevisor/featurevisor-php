<?php

namespace Featurevisor\Schemas\Internal;

/**
 * A schema's messages, and the depth of the field path they start at.
 *
 * @internal
 */
final class Scope
{
    public \stdClass $messages;
    public int $base;

    public function __construct(\stdClass $messages, int $base)
    {
        $this->messages = $messages;
        $this->base = $base;
    }
}
