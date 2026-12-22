<?php

namespace Featurevisor\Schemas;

/**
 * What validating a value found: the value as given, and its issues, empty when it passes.
 */
final class ValidationResult implements \JsonSerializable
{
    /** @var mixed The value as given. */
    public $value;
    /** @var array<int, Issue> */
    public array $issues;

    /**
     * @param mixed $value
     * @param array<int, Issue> $issues
     */
    public function __construct($value, array $issues)
    {
        $this->value = $value;
        $this->issues = $issues;
    }

    public function isValid(): bool
    {
        return $this->issues === [];
    }

    /** The issues by field, for showing them next to inputs or in an error response. */
    public function flatten(): FlattenedIssues
    {
        return FlattenedIssues::of($this->issues);
    }

    /**
     * Standard Schema's one shape: the value when it passes, the issues when it fails, and nothing else.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->issues === [] ? ['value' => $this->value] : ['issues' => $this->issues];
    }
}
