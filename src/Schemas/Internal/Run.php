<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\Schemas\SchemaIssue;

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
    /** @var array<int, SchemaIssue> */
    public array $issues = [];
    public bool $trial;
    public bool $failed = false;
    /**
     * The paths of the issues of shape found so far, which hold back the issues entries that read them.
     *
     * @var array<int, array<int, string|int>>
     */
    public array $shapes = [];
    /** How many references the walk follows at this point, which only a value nested as deep can need. */
    public int $depth;
    /**
     * The references being followed, each key beside how deep in the value it was followed, so one that
     * comes back to its schema at the same value fails at once, rather than after as many steps as its
     * branches multiply to.
     *
     * @var array<int, string|int>
     */
    public array $following = [];
    /** Answers conditions in the schema's package evaluation, with the context its modules leave: (conditions, input reader) => bool. */
    public Closure $match;
    /** @var callable|null Reads what a keyword or an entry's param names, in the same evaluation: (source) => value or the absent marker. */
    public $read = null;
    /** Whether the schema has mutations that always apply, which a handle outside a view walks with. */
    public bool $always = false;
    /** How the value is read, for a schema that does not read every value as given. */
    public ?Reading $reading = null;
    /** Reports only the issue entries of the objects above this depth, for a field of a view, which judges the entries around it on the whole input and its own below it. */
    public ?int $entriesAbove = null;
    /** With it, a validation only notes where an issue entry reports, without wording anything. */
    public ?PathTree $entries = null;
    /**
     * What each branch tried said of a value, by the branch and the value's path, shared with the trials
     * of this validation.
     *
     * @var \ArrayObject<string, array<int, array<int, mixed>>>|null
     */
    public ?\ArrayObject $trials = null;
    /**
     * Which mutations matched each node and value this validation asked about, as node, value and id in turn,
     * at most 32 of them, so reading a value and judging it ask the SDK once.
     *
     * @var array<int, mixed>
     */
    public array $matched = [];

    public function __construct(string $schema, Sources $sources, ?callable $translate, Closure $match, bool $trial = false, int $depth = 0)
    {
        $this->schema = $schema;
        $this->sources = $sources;
        $this->translate = $translate;
        $this->match = $match;
        $this->trial = $trial;
        $this->depth = $depth;
    }

    /** A run that only notes whether a branch failed, without wording anything. */
    public function trialRun(): self
    {
        $trial = new self($this->schema, $this->sources, $this->translate, $this->match, true, $this->depth);
        $trial->read = $this->read;
        $trial->reading = $this->reading;
        $trial->following = $this->following;
        $trial->always = $this->always;
        $trial->trials = $this->trials;
        return $trial;
    }
}
