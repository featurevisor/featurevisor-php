<?php

namespace Featurevisor\Schemas;

use Featurevisor\Schemas\Internal\Paths;

/**
 * One problem with a value, with what an application needs to word it.
 */
final class SchemaIssue implements \JsonSerializable
{
    /** The issue worded, such as 'Value at "email" is required.'. */
    public string $message;
    /**
     * Where the issue is in the value: keys and indexes.
     *
     * @var array<int, string|int>
     */
    public array $path;
    /** What went wrong, such as "required", "minLength" or "refine". */
    public string $code;
    /**
     * What the message is filled from, such as ['minLength' => 8, 'length' => 3].
     *
     * @var array<string, mixed>
     */
    public array $params;
    /** The schema's key. */
    public string $schema;
    /** The key of the mutation that set the rule this issue reports, if one did. */
    public ?string $mutation;

    /**
     * An issue of your own, such as one from a unique index: the message, where it is, and a code. The params and
     * the schema are empty unless given.
     *
     * @param array<int, string|int> $path
     * @param array<string, mixed> $params
     */
    public function __construct(string $message, array $path, string $code, array $params = [], string $schema = '', ?string $mutation = null)
    {
        $this->message = $message;
        $this->path = $path;
        $this->code = $code;
        $this->params = $params;
        $this->schema = $schema;
        $this->mutation = $mutation;
    }

    /**
     * An issue of your own, such as one from a unique index, as the path, the code and the message, with empty
     * params and schema. Order issues with it, or flatten them with Schemas::flattenIssues.
     *
     * @param array<int, string|int> $path
     */
    public static function of(array $path, string $code, string $message): self
    {
        return new self($message, $path, $code);
    }

    /** The path as a field name with dots, such as "items.0.name". */
    public function field(): string
    {
        return Paths::join($this->path);
    }

    /** @internal */
    public function withMessage(string $message): self
    {
        return new self($message, $this->path, $this->code, $this->params, $this->schema, $this->mutation);
    }

    /** @internal */
    public function withMutation(?string $mutation): self
    {
        return new self($this->message, $this->path, $this->code, $this->params, $this->schema, $mutation);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        // A key or a value from a request can be no UTF-8, which json_encode refuses the whole response for.
        $issue = ['message' => self::utf8($this->message), 'path' => self::utf8($this->path), 'code' => $this->code, 'params' => (object) self::utf8($this->params), 'schema' => $this->schema];
        if ($this->mutation !== null) $issue['mutation'] = $this->mutation;
        return $issue;
    }

    /**
     * A value with each text that is no UTF-8 written as U+FFFD writes it.
     *
     * @internal
     * @param mixed $value
     * @return mixed
     */
    public static function utf8($value)
    {
        if (is_string($value)) {
            return preg_match('//u', $value) === 1 ? $value : (string) json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if ($value instanceof \stdClass) return (object) self::utf8(get_object_vars($value));
        if (!is_array($value)) return $value;
        $made = [];
        foreach ($value as $key => $item) $made[is_string($key) ? self::utf8($key) : $key] = self::utf8($item);
        return $made;
    }

    public function __toString(): string
    {
        return ($this->path === [] ? '' : $this->field().': ').$this->message.' ('.$this->code.')';
    }
}
