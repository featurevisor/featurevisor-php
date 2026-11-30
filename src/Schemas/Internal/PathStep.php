<?php

namespace Featurevisor\Schemas\Internal;

/**
 * One step of a field path: a key, an index, [] for every item or * for every value.
 *
 * @internal
 */
final class PathStep
{
    public const KEY = 'key';
    public const INDEX = 'index';
    public const ITEMS = 'items';
    public const VALUES = 'values';

    public string $kind;
    public ?string $key;
    public ?int $index;

    public function __construct(string $kind, ?string $key = null, ?int $index = null)
    {
        $this->kind = $kind;
        $this->key = $key;
        $this->index = $index;
    }

    public function part(): string
    {
        switch ($this->kind) {
            case self::KEY: return (string) $this->key;
            case self::INDEX: return (string) $this->index;
            case self::ITEMS: return '[]';
            default: return '*';
        }
    }
}
