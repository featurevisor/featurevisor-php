<?php

namespace Featurevisor\Schemas;

/**
 * Issues' messages grouped by field, in the shape of Zod's flattenError.
 */
final class FlattenedIssues implements \JsonSerializable
{
    /**
     * Messages about the value as a whole.
     *
     * @var array<int, string>
     */
    public array $formErrors;
    /**
     * Messages by field name, such as "email" or "items.0.name".
     *
     * @var array<string, array<int, string>>
     */
    public array $fieldErrors;

    /**
     * @param array<int, string> $formErrors
     * @param array<string, array<int, string>> $fieldErrors
     */
    public function __construct(array $formErrors, array $fieldErrors)
    {
        $this->formErrors = $formErrors;
        $this->fieldErrors = $fieldErrors;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['formErrors' => SchemaIssue::utf8($this->formErrors), 'fieldErrors' => (object) SchemaIssue::utf8($this->fieldErrors)];
    }
}
