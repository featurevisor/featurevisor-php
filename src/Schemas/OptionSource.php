<?php

namespace Featurevisor\Schemas;

use Closure;

/**
 * Choices for a field that come from the application, such as cities from a
 * service: search suggests them as a person types, and lookup checks a value
 * when validating, null or false for none and an array for what it says about
 * the choice, which reports enum when it finds nothing.
 */
final class OptionSource
{
    public string $key;
    public string $path;
    public ?Closure $search;
    public ?Closure $lookup;
    /** @var array<int, string> */
    public array $reads;
    public ?string $message;

    /** @param array<int, string> $reads */
    public function __construct(string $key, string $path, ?callable $search = null, ?callable $lookup = null, array $reads = [], ?string $message = null)
    {
        $this->key = $key;
        $this->path = $path;
        $this->search = $search === null ? null : Closure::fromCallable($search);
        $this->lookup = $lookup === null ? null : Closure::fromCallable($lookup);
        $this->reads = $reads;
        $this->message = $message;
    }
}
