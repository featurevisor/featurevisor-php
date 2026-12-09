<?php

namespace Featurevisor\Internal;

/**
 * A package's conditions as the engine reads them, with the construct this SDK
 * does not know found in them for each set of readers.
 */
final class PackageCheck
{
    /**
     * The conditions the engine answers: text as parsed, or the object a package
     * gave, which the check holds, so no other object takes its id.
     *
     * @var mixed
     */
    public $conditions;

    /** Bounds the sets of reader names kept, which start over once it is reached. */
    private const NAMES_LIMIT = 4096;

    /** @var array<string, string> The construct found for each set of reader names, '' when the SDK knows them all. */
    public array $found = [];

    /** @param mixed $conditions */
    public function __construct($conditions)
    {
        $this->conditions = $conditions;
    }

    /**
     * The construct found with these readers, looked for on the first call with
     * their names and kept for later calls, until the sets kept start over.
     *
     * @param array<string, callable> $readers
     */
    public function found(array $readers, string $names): string
    {
        if (isset($this->found[$names])) return $this->found[$names];
        if (count($this->found) >= self::NAMES_LIMIT) $this->found = [];
        return $this->found[$names] = Supported::find($this->conditions, $readers === [] ? null : $readers) ?? '';
    }
}
