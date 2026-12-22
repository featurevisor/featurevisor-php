<?php

namespace Featurevisor\Schemas;

/**
 * Thrown by parse when a value fails, with the issues found.
 */
final class SchemaException extends \RuntimeException
{
    private string $schema;
    /** @var array<int, SchemaIssue> */
    private array $issues;

    /** @param array<int, SchemaIssue> $issues */
    public function __construct(string $schema, array $issues)
    {
        $this->schema = $schema;
        $this->issues = $issues;
        $count = count($issues) === 1 ? '1 issue' : count($issues).' issues';
        parent::__construct(trim($schema.': '.$count.'. '.($issues[0]->message ?? '')));
    }

    /** The schema's key. */
    public function getSchema(): string
    {
        return $this->schema;
    }

    /** @return array<int, SchemaIssue> */
    public function getIssues(): array
    {
        return $this->issues;
    }

    /** The issues by field, for showing them next to inputs or in an error response. */
    public function getFlattened(): FlattenedIssues
    {
        return Schemas::flattenIssues($this->issues);
    }
}
