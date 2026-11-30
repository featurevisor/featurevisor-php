<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * A check in code as a handle runs it: a source's lookup or a refinement, from the handle's own steps.
 *
 * @internal
 */
final class Check
{
    public const REFINE = 'refine';
    public const LOOKUP = 'lookup';

    public string $key;
    public ?string $message;
    public string $kind;
    /** @var array<int, PathStep> */
    public array $steps;
    /** @var array<int, array<int, PathStep>> */
    public array $reads;
    public Closure $callable;
    /** The path the refinement or source was written with, empty for the schema itself. */
    public string $path;

    /**
     * @param array<int, PathStep> $steps
     * @param array<int, array<int, PathStep>> $reads
     */
    public function __construct(string $key, ?string $message, string $kind, array $steps, array $reads, Closure $callable, string $path = '')
    {
        $this->key = $key;
        $this->message = $message;
        $this->kind = $kind;
        $this->steps = $steps;
        $this->reads = $reads;
        $this->callable = $callable;
        $this->path = $path;
    }
}
