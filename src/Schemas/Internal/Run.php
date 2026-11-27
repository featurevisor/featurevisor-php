<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\Schemas\Issue;

/**
 * One validation: where issues go and how they are worded.
 *
 * @internal
 */
final class Run
{
    public string $schema;
    public Sources $sources;
    /** @var callable|null */
    public $translate;
    /** @var array<int, Issue> */
    public array $issues = [];
    public bool $trial;
    public bool $failed = false;
    public int $shape;
    /** How many references the walk follows at this point, which only a value nested as deep can need. */
    public int $depth;
    /** Answers conditions in the schema's package evaluation, with the context its modules leave: (conditions, input reader) => bool. */
    public Closure $match;

    public function __construct(string $schema, Sources $sources, ?callable $translate, Closure $match, bool $trial = false, int $shape = 0, int $depth = 0)
    {
        $this->schema = $schema;
        $this->sources = $sources;
        $this->translate = $translate;
        $this->match = $match;
        $this->trial = $trial;
        $this->shape = $shape;
        $this->depth = $depth;
    }

    public function trialRun(): self
    {
        return new self($this->schema, $this->sources, $this->translate, $this->match, true, $this->shape, $this->depth);
    }
}
