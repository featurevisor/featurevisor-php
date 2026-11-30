<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Where a path leads in a schema: the node there, its message path and scopes, the value there in a view, and whether the object around it requires it.
 *
 * @internal
 */
final class Location
{
    /** @var mixed */
    public $node;
    /** @var array<int, string> */
    public array $mpath;
    /** @var array<int, Scope> */
    public array $scopes;
    /** @var mixed */
    public $value;
    public bool $required;

    /**
     * @param mixed $node
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     * @param mixed $value
     */
    public function __construct($node, array $mpath, array $scopes, $value, bool $required)
    {
        $this->node = $node;
        $this->mpath = $mpath;
        $this->scopes = $scopes;
        $this->value = $value;
        $this->required = $required;
    }
}
