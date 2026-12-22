<?php

namespace Featurevisor\Schemas;

/**
 * What a message callable and a translator get besides the issue: the context validation uses.
 */
final class MessageInfo
{
    /** @var callable(): array<string, mixed>|null */
    private $make;
    /** @var array<string, mixed>|null */
    private ?array $context = null;

    /** @param (callable(): array<string, mixed>)|null $make */
    public function __construct(?callable $make = null)
    {
        $this->make = $make;
    }

    /**
     * Info for a context already made.
     *
     * @internal
     * @param array<string, mixed> $context
     */
    public static function of(array $context): self
    {
        $info = new self();
        $info->context = $context;
        return $info;
    }

    /**
     * The instance's context, with any given to the validation merged over it, merged only when read.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context ??= $this->make !== null ? ($this->make)() : [];
    }
}
