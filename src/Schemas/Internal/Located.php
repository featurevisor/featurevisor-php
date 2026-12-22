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
    /** @var mixed The value as the rules read it. */
    public $value;
    /** @var mixed The whole input as the rules read it, in a view from the schema's root, or the value. */
    public $input;
    /** @var array<int, string> */
    public array $mpath = [];
    /** @var array<int, Scope> */
    public array $scopes = [];
    public bool $required = false;
    public ?string $dependentOn = null;
    /** @var mixed */
    public $around = null;
    /** Whether the field, or one it sits in, is excluded, so nothing about it is judged. */
    public bool $excluded = false;
    /**
     * For a field of a view, the view's whole input: its validator, the input with the field's value in its place, where
     * it sits and the field's path from the view's root, whose objects' entries about the field it runs.
     *
     * @var array{0: Closure, 1: mixed, 2: Position, 3: array<int, string|int>}|null
     */
    public ?array $whole = null;
    /** What the view keeps of its own values, when the field is validated with the value it holds. */
    public ?Judged $judged = null;
    /** For a list's item without a title of its own, the list's. */
    public ?string $listTitle = null;

    /**
     * The schema itself, which has no path to follow, or a field's own once its fields are set.
     *
     * @param mixed $node
     * @param mixed $value
     */
    public function __construct(Closure $validate, $node, $value)
    {
        $this->validate = $validate;
        $this->node = $node;
        $this->value = $value;
        $this->input = $value;
    }
}
