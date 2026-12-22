<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Where a path leads in a schema: the node there, its message path and scopes, the value there in a view,
 * and what the object around it says of it.
 *
 * @internal
 */
final class Location
{
    /** @var mixed */
    public $node;
    /** @var array<int, string> */
    public array $mpath;
    /** @var array<int, Scope> Schema messages of the nodes on the way, not the field's own, which validating it adds. */
    public array $scopes;
    /** @var mixed The field's value in a view's values, or the absent marker. */
    public $value;
    /** Whether the object the field sits in requires it, after that object's mutations in a view. */
    public bool $required;
    /** The key beside the field, in a view's values, that brings it along through dependentRequired. */
    public ?string $dependentOn;
    /** @var mixed The object the field sits in, in a view's values. */
    public $around;
    /** Whether the field, or one it sits in, is excluded. */
    public bool $excluded;
    /** Whether the path names no one value, outside a view or past [] or *, so any variant can be there. */
    public bool $open;
    /** Whether an object the field sits in is read only, which makes the field read only too. */
    public bool $readOnly = false;

    /**
     * @param mixed $node
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     * @param mixed $value
     * @param mixed $around
     */
    public function __construct($node, array $mpath, array $scopes, $value, bool $required, ?string $dependentOn, $around, bool $excluded, bool $open)
    {
        $this->node = $node;
        $this->mpath = $mpath;
        $this->scopes = $scopes;
        $this->value = $value;
        $this->required = $required;
        $this->dependentOn = $dependentOn;
        $this->around = $around;
        $this->excluded = $excluded;
        $this->open = $open;
    }
}
