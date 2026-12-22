<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * Where a field sits in its schema, and how its value is read there.
 *
 * @internal
 */
final class Located
{
    public Closure $validate;
    /** @var mixed */
    public $node;
    /** @var array<int, string> */
    public array $mpath;
    /** @var array<int, Scope> */
    public array $scopes;
    public bool $required;
    public ?string $dependentOn;
    /** @var mixed */
    public $around;
    /** Whether the field, or one it sits in, is excluded, so nothing about it is judged. */
    public bool $excluded;
    /** @var mixed The value as the rules read it. */
    public $value;
    /** @var mixed The whole input as the rules read it, in a view from the schema's root, or the value. */
    public $input;

    /**
     * @param mixed $node
     * @param mixed $value
     * @param mixed $input
     */
    public function __construct(Closure $validate, $node, Location $field, $value, $input)
    {
        $this->validate = $validate;
        $this->node = $node;
        $this->mpath = $field->mpath;
        $this->scopes = $field->scopes;
        $this->required = $field->required;
        $this->dependentOn = $field->dependentOn;
        $this->around = $field->around;
        $this->excluded = $field->excluded;
        $this->value = $value;
        $this->input = $input;
    }
}
