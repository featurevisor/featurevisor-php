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
    /** Whether a place under another has made its lookup. */
    private bool $made = false;
    /** For a list's item without a title of its own, the list's, which its issues carry instead. */
    public ?string $listTitle = null;
    /** For a field's handle's own place, the key of the open object's value it validates. */
    public ?string $openKey = null;
    /** @var string|int */
    private $key = '';
    private string $mkey = '';
    /** @var array<int, \stdClass> The messages of nodes that set them on this place while their rules run, which words issues here. */
    private array $messages = [];
    /** The title a node set on this place, for the field's issues. */
    private ?string $title = null;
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
    public static function under(Position $parent, $key, string $mkey, $around, ?string $listTitle = null): self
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
        $place->listTitle = $listTitle;
        return $place;
    }

    /** For a value of an open object, its key, which every issue about the value carries in its params. */
    public function valueKey(): ?string
    {
        return $this->openKey ?? ($this->mkey === '*' ? (string) $this->key : null);
    }

    /**
     * The next field or item of the same object or list, moving the place rather than making one. Nothing
     * keeps a place once the walk below it returns, since an issue takes its path and words as it is reported.
     *
     * @param string|int $key
     */
    public function move($key, string $mkey): void
    {
        $this->key = $key;
        $this->mkey = $mkey;
        $this->made = false;
        unset($this->path, $this->lookup);
    }

    /**
     * This place under a node's messages and title, while its rules run. A place that has not made its
     * path or lookup yet still makes them only when asked.
     */
    public function within(?\stdClass $messages, ?string $title): self
    {
        $place = clone $this;
        if ($this->parent === null || $this->made) {
            $above = $this->lookup;
            $scopes = $messages !== null ? [...$above->scopes, new Scope($messages, count($above->mpath))] : $above->scopes;
            // A reference's own title wins over the title of the schema it references.
            $place->lookup = new Lookup($above->mpath, $scopes, $above->title ?? $title, $above->own);
            return $place;
        }
        if ($messages !== null) $place->messages[] = $messages;
        $place->title ??= $title;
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
        $mpath = [...$above->mpath, $this->mkey];
        $scopes = $above->scopes;
        foreach ($this->messages as $messages) $scopes[] = new Scope($messages, count($mpath));
        $this->lookup = new Lookup($mpath, $scopes, $this->title);
        $this->made = true;
        return $this->lookup;
    }
}
