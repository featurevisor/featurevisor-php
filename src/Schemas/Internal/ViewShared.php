<?php

namespace Featurevisor\Schemas\Internal;

/**
 * What the handles of one view share: what its nodes were adjusted to, and its values as the rules read them.
 *
 * @internal
 */
final class ViewShared
{
    /** @var mixed The entry the datafile held. */
    public $entry;
    public string $version;
    /** @var \WeakMap<\stdClass, \ArrayObject<string, array{0: mixed, 1: mixed}>> */
    public \WeakMap $adjusted;
    /** @var array{values: mixed}|null The values as the rules read them, once a handle has asked. */
    public ?array $read = null;
    public ?Judged $judged = null;

    /** @param mixed $entry */
    public function __construct($entry, string $version)
    {
        $this->entry = $entry;
        $this->version = $version;
        $this->adjusted = new \WeakMap();
    }
}
