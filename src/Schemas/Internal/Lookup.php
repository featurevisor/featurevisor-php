<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Where a field's messages come from: its message path, the schema messages around it, its title and an entry's own message.
 *
 * @internal
 */
final class Lookup
{
    /** @var array<int, string> */
    public array $mpath;
    /** @var array<int, Scope> */
    public array $scopes;
    public ?string $title;
    public ?string $own;

    /**
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     */
    public function __construct(array $mpath = [], array $scopes = [], ?string $title = null, ?string $own = null)
    {
        $this->mpath = $mpath;
        $this->scopes = $scopes;
        $this->title = $title;
        $this->own = $own;
    }
}
