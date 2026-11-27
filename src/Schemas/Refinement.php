<?php

namespace Featurevisor\Schemas;

use Closure;

/**
 * A check in code that rules cannot express, such as whether a username is
 * taken. The check gets the value at its path and the CheckInfo, and passes
 * with true. It runs after the rules, and only where they found no issue at or
 * inside its path, nor in a field it reads. A check that throws reports refineError.
 *
 *     new Refinement(
 *         key: 'passwordsMatch',
 *         path: 'confirm',
 *         reads: ['password'],
 *         message: 'Passwords must match',
 *         check: fn ($value, CheckInfo $info) => $value === $info->read('password'),
 *     );
 */
final class Refinement
{
    public string $key;
    public Closure $check;
    /** The field it checks, such as "confirm" or "items[].name", or empty for the whole value. */
    public string $path;
    /** @var array<int, string> The fields it reads besides its own. */
    public array $reads;
    public ?string $message;

    /** @param array<int, string> $reads */
    public function __construct(string $key, callable $check, string $path = '', array $reads = [], ?string $message = null)
    {
        $this->key = $key;
        $this->check = Closure::fromCallable($check);
        $this->path = $path;
        $this->reads = $reads;
        $this->message = $message;
    }
}
