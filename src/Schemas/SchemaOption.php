<?php

namespace Featurevisor\Schemas;

use Featurevisor\Schemas\Internal\Values;

/**
 * A choice a field allows, as its value with what the schema says about it, such as its title.
 */
final class SchemaOption implements \JsonSerializable
{
    /** @var mixed */
    public $value;
    public ?string $title;
    /** @var array<string, mixed> What the schema or the source says about the choice, its value included. */
    public array $fields;
    /** @var mixed The value as the schema holds it, for comparing. */
    private $schemaValue;

    /**
     * @param mixed $value
     * @param array<string, mixed> $fields
     */
    public function __construct($value, array $fields = [])
    {
        $this->schemaValue = Values::plain($value);
        $this->value = Values::native($this->schemaValue);
        $fields['value'] = $this->value;
        $this->fields = $fields;
        $this->title = is_string($fields['title'] ?? null) ? $fields['title'] : null;
    }

    /**
     * @internal
     * @param mixed $value
     * @param mixed $entry
     */
    public static function fromSchema($value, $entry): self
    {
        $fields = Values::native($entry instanceof \stdClass ? $entry : new \stdClass());
        $option = new self(Values::native($value), is_array($fields) ? $fields : []);
        $option->schemaValue = $value;
        return $option;
    }

    /**
     * @internal
     * @return mixed
     */
    public function schemaValue()
    {
        return $this->schemaValue;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->fields;
    }
}
