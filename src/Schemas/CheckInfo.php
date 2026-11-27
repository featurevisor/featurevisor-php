<?php

namespace Featurevisor\Schemas;

use Featurevisor\Schemas\Internal\Paths;
use Featurevisor\Schemas\Internal\PathStep;

/**
 * What a check in code gets besides the value at its path: the whole input and the context.
 */
final class CheckInfo
{
    /** @var mixed The whole input, with objects as arrays. */
    public $input;
    /** @var array<string, mixed> */
    public array $context;

    /**
     * @param mixed $input
     * @param array<string, mixed> $context
     */
    public function __construct($input, array $context)
    {
        $this->input = $input;
        $this->context = $context;
    }

    /**
     * The value at a path in the input, such as "password" or "items.0.name", or null.
     *
     * @return mixed
     */
    public function read(string $path)
    {
        $current = $this->input;
        foreach (Paths::parse($path) as $step) {
            if ($step->kind === PathStep::KEY && is_array($current) && array_key_exists((string) $step->key, $current)) {
                $current = $current[$step->key];
            } elseif ($step->kind === PathStep::INDEX && is_array($current) && array_key_exists((int) $step->index, $current)) {
                $current = $current[$step->index];
            } else {
                return null;
            }
        }
        return $current;
    }
}
