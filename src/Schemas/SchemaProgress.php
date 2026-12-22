<?php

namespace Featurevisor\Schemas;

/**
 * What a form has yet to fill: every field required now, and those of them without a value, by their
 * paths with each row's index, such as "guests.0.name". Fields are listed in the order the rules ask
 * for them, then by name.
 */
final class SchemaProgress implements \JsonSerializable
{
    /** @var array<int, string> */
    public array $required;
    /** @var array<int, string> */
    public array $missing;

    /**
     * @param array<int, string> $required
     * @param array<int, string> $missing
     */
    public function __construct(array $required = [], array $missing = [])
    {
        $this->required = $required;
        $this->missing = $missing;
    }

    /** @return array<string, array<int, string>> */
    public function jsonSerialize(): array
    {
        return ['required' => $this->required, 'missing' => $this->missing];
    }
}
