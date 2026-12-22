<?php

namespace Featurevisor\Schemas;

/**
 * The codes a SchemaIssue has, as constants, so a typo in a `switch` is an error and an editor completes them.
 * The values are the strings on the wire, the keyword that failed, as in JavaScript.
 */
final class IssueCode
{
    public const TYPE = 'type';
    public const CONST = 'const';
    public const ENUM = 'enum';
    public const MINIMUM = 'minimum';
    public const MAXIMUM = 'maximum';
    public const EXCLUSIVE_MINIMUM = 'exclusiveMinimum';
    public const EXCLUSIVE_MAXIMUM = 'exclusiveMaximum';
    public const MULTIPLE_OF = 'multipleOf';
    public const MIN_LENGTH = 'minLength';
    public const MAX_LENGTH = 'maxLength';
    public const PATTERN = 'pattern';
    public const FORMAT = 'format';
    public const MIN_ITEMS = 'minItems';
    public const MAX_ITEMS = 'maxItems';
    public const UNIQUE_ITEMS = 'uniqueItems';
    public const REQUIRED = 'required';
    public const ADDITIONAL_PROPERTIES = 'additionalProperties';
    public const ONE_OF = 'oneOf';
    public const REFINE = 'refine';
    public const REFINE_ERROR = 'refineError';
    public const SCHEMA_NOT_FOUND = 'schemaNotFound';

    private function __construct()
    {
    }
}
