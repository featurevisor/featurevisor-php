<?php

namespace Featurevisor\Schemas;

/**
 * What validating a value found: its issues, empty when it passes, and the value, as the rules read it when it
 * passes and as given when it fails.
 */
final class SchemaResult implements \JsonSerializable
{
    /** @var mixed */
    public $value;
    /** @var array<int, SchemaIssue> */
    public array $issues;

    /**
     * @param mixed $value
     * @param array<int, SchemaIssue> $issues
     */
    public function __construct($value, array $issues)
    {
        $this->value = $value;
        $this->issues = $issues;
    }

    /** Whether the value passes, with no issues. */
    public function isValid(): bool
    {
        return $this->issues === [];
    }

    /** The issues by field, for showing them next to inputs or in an error response. */
    public function flattened(): FlattenedIssues
    {
        return Schemas::flattenIssues($this->issues);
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
