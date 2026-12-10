<?php

namespace Featurevisor;

use Closure;

/**
 * What the callback of the module API's evaluate and read gets: the context after
 * every module's beforeEvaluation, as a getter's conditions see it, and conditions
 * answered with it in the evaluation's one dependency session.
 */
final class PackageEvaluationScope
{
    /** @var array<string, mixed> */
    private array $context;

    private Closure $match;

    /** @param array<string, mixed> $context */
    public function __construct(array $context, Closure $match)
    {
        $this->context = $context;
        $this->match = $match;
    }

    /** @return array<string, mixed> */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * Answers conditions as the module API's matchConditions does, with readers
     * for leaves only the package knows, such as input, returning
     * Conditions::missingValue() for no value. In read, a condition that cannot
     * be answered reports evaluation_error and does not match. In evaluate, it
     * throws, and so does every later one, so the evaluation answers error.
     *
     * @param mixed $conditions
     * @param array<string, callable> $readers
     */
    public function matchConditions($conditions, array $readers = []): bool
    {
        return ($this->match)($conditions, $readers);
    }
}
