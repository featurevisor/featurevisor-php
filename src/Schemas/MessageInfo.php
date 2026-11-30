<?php

namespace Featurevisor\Schemas;

/**
 * What a message callable and a translator get besides the issue: the context validation uses.
 */
final class MessageInfo
{
    /** @var callable(): array<string, mixed> */
    private $make;
    /** @var array<string, mixed>|null */
    private ?array $context = null;

    /** @param callable(): array<string, mixed> $make */
    public function __construct(callable $make)
    {
        $this->make = $make;
    }

    /**
     * The instance's context, with any given to the validation merged over it, merged only when read.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context ??= ($this->make)();
    }
}
