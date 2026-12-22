<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Where a validator is in the value, and how issues there are worded. A place made for a field or an
 * item keeps its parent and its own key, and builds its path and its lookup the first time they are
 * read, which a value that passes never does.
 *
 * @internal
 */
final class Position
{
    /** @var array<int, string|int> */
    public array $path;
    public Lookup $lookup;
    /** @var mixed The object the field sits in, whose fields a lookup's key can read. */
    public $around;
    private ?Position $parent = null;
    /** @var string|int */
    private $key = '';
    private string $mkey = '';
    /** A place with no path or lookup yet, which every place under another is cloned from. */
    private static ?Position $unbuilt = null;

    /**
     * @param array<int, string|int> $path
     * @param mixed $around
     */
    public function __construct(array $path, Lookup $lookup, $around = null)
    {
        $this->path = $path;
        $this->lookup = $lookup;
        $this->around = $around;
    }

    /**
     * The place of a field, or of an item with `[]`, or of the value of an open object with `*`, under a place.
     *
     * @param string|int $key
     * @param mixed $around
     */
    public static function under(Position $parent, $key, string $mkey, $around): self
    {
        if (self::$unbuilt === null) {
            $unbuilt = new self([], new Lookup());
            // Unset, not just unassigned, so that reading either asks __get, in every clone too.
            unset($unbuilt->path, $unbuilt->lookup);
            self::$unbuilt = $unbuilt;
        }
        // A clone costs less than the constructor and two unsets, once for every field and item.
        $place = clone self::$unbuilt;
        $place->around = $around;
        $place->parent = $parent;
        $place->key = $key;
        $place->mkey = $mkey;
        return $place;
    }

    /** @return array<int, string|int>|Lookup */
    public function __get(string $name)
    {
        if ($name === 'path') {
            $this->path = [...$this->parent->path, $this->key];
            return $this->path;
        }
        if ($name !== 'lookup') throw new \LogicException('No property '.$name);
        $above = $this->parent->lookup;
        $this->lookup = new Lookup([...$above->mpath, $this->mkey], $above->scopes);
        return $this->lookup;
    }
}
