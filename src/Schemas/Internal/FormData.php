<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Reads form data by a schema's types: names such as `address.city` or `items[0].name` nest, a name given
 * several times fills an array field, an empty string is absent, or null for a nullable field, numbers
 * and booleans are read from their text, and names the schema does not describe are left out. So is a
 * name with an index no smaller than the number of entries, and one that would leave the lists more gaps
 * than that number, since no form sends either.
 *
 * @internal
 */
final class FormData
{
    /** How many steps a name can have. */
    private const MAX_STEPS = 256;
    private const NUMBER = '/\A[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?\z/';

    /**
     * The names and texts of a urlencoded body, as a browser posts them, in order and as posted. PHP's
     * `$_POST` would turn `a.b` into `a_b` and `a[0][b]` into nested arrays before anyone saw them.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function parseBody(string $body): array
    {
        $entries = [];
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') continue;
            $at = strpos($pair, '=');
            $entries[] = $at === false
                ? [self::clean(urldecode($pair)), '']
                : [self::clean(urldecode(substr($pair, 0, $at))), self::clean(urldecode(substr($pair, $at + 1)))];
        }
        return $entries;
    }

    /**
     * The names and texts of the array a framework hands over, such as `$_POST`: a name holds text, or a list of
     * texts for a name given several times, and a map inside it is names under it, so `['a' => ['b' => '1']]` is
     * `a.b`. Numbers and booleans are read as their text, and null as an empty text.
     *
     * @param array<int|string, mixed> $data
     * @return array<int, array{0: string, 1: string}>
     */
    public static function fromMap(array $data, string $prefix = '', int $depth = 0): array
    {
        $entries = [];
        if ($depth > 32) return $entries;
        foreach ($data as $name => $value) {
            $name = $prefix === '' ? (string) $name : $prefix.'.'.$name;
            if (is_array($value) && Values::isList($value) && count(array_filter($value, 'is_array')) === 0) {
                foreach ($value as $item) $entries[] = [self::clean($name), self::clean(self::text($item))];
            } elseif (is_array($value)) {
                array_push($entries, ...self::fromMap($value, $name, $depth + 1));
            } else {
                $entries[] = [self::clean($name), self::clean(self::text($value))];
            }
        }
        return $entries;
    }

    /** @param mixed $value */
    private static function text($value): string
    {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if ($value === null) return '';
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Text with each invalid UTF-8 sequence read as U+FFFD, one for each maximal bad part, as URLSearchParams reads
     * it in JavaScript, so what is read can always be written as JSON.
     */
    public static function clean(string $text): string
    {
        if (preg_match('//u', $text) === 1) return $text;
        return (string) preg_replace_callback(
            '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]|\xF0[\x90-\xBF][\x80-\xBF]?|[\xF1-\xF3][\x80-\xBF]{1,2}|\xF4[\x80-\x8F][\x80-\xBF]?|[\x80-\xFF]/',
            static fn(array $match): string => ($match[1] ?? '') !== '' ? $match[1] : "\u{FFFD}",
            $text
        );
    }

    /** @param mixed $value */
    private static function kind($value): string
    {
        return is_bool($value) ? 'boolean' : (Values::isNumber($value) ? 'number' : (is_string($value) ? 'string' : 'object'));
    }

    /**
     * The one kind every listed value has, so `enum: [1, 2]` reads as a number, or null.
     *
     * @param array<int, mixed> $values
     */
    private static function listedType(array $values): ?string
    {
        $kinds = [];
        foreach ($values as $value) {
            if ($value !== null) $kinds[self::kind($value)] = true;
        }
        if (count($kinds) !== 1) return null;
        $kind = array_key_first($kinds);
        return $kind === 'number' || $kind === 'boolean' ? $kind : null;
    }

    /**
     * The rules a field's text is read by: a nullable field's are its other branch's.
     *
     * @param mixed $node
     */
    private static function fieldType($node, Store $resolver): ?string
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null) return null;
        $type = Values::get($resolved, 'type');
        if (is_string($type)) return $type;
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return self::listedType($enum);
        if (Values::has($resolved, 'const')) return self::listedType([$resolved->const]);
        if (Values::isList(Values::get($resolved, 'oneOf'))) {
            $branch = Derived::nonNullBranch($resolved, $resolver);
            $branchType = Values::get($branch, 'type');
            if (is_string($branchType)) return $branchType;
        }
        return null;
    }

    /**
     * Text from a form, read by the type it fills. A number that a double cannot hold exactly, an
     * integer beyond a safe one included, stays the text it was, which its rules refuse, rather than
     * becoming another number.
     *
     * @return mixed
     */
    private static function readText(string $raw, ?string $type)
    {
        if ($type === 'integer' || $type === 'number') {
            $trimmed = Values::trim($raw);
            if (preg_match(self::NUMBER, $trimmed) !== 1) return $raw;
            $number = (float) $trimmed;
            $whole = is_finite($number) && floor($number) === $number;
            $held = $type === 'integer' && $whole ? abs($number) <= 9007199254740991.0 : is_finite($number);
            if (!$held) return $raw;
            return $whole && abs($number) <= 9007199254740991.0 ? (int) $number : $number;
        }
        if ($type === 'boolean') {
            if ($raw === 'on' || $raw === 'true') return true;
            if ($raw === 'false') return false;
        }
        return $raw;
    }

    /** What a step names in the object or list it is in. @return string|int */
    private static function keyOf(PathStep $step)
    {
        return $step->kind === PathStep::INDEX ? (int) $step->index : ($step->kind === PathStep::KEY ? (string) $step->key : '*');
    }

    /** A container for what a step leads to: a list for an index, an object for a key. */
    private static function make(?PathStep $next)
    {
        return $next !== null && ($next->kind === PathStep::INDEX || $next->kind === PathStep::ITEMS) ? [] : new \stdClass();
    }

    /** Whether a value can hold what a path goes on to. @param mixed $value */
    private static function holds($value): bool
    {
        return is_array($value) || ($value instanceof \stdClass);
    }

    /**
     * Sets a value at a path, making the objects and lists on the way. With `$keep`, an existing value
     * stays. A path that would leave more gaps in the lists on its way than `$room` has left sets
     * nothing, so a few names never fill millions of rows. A gap holds the absent marker until the
     * form is settled.
     *
     * @param array<int, PathStep> $steps
     * @param mixed $value
     * @param array{gaps: int} $room
     */
    private static function setAt(\stdClass $root, array $steps, $value, array &$room, bool $keep = false): void
    {
        $absent = Values::absent();
        // The gaps the path leaves in the lists it passes and those it makes, before anything is set.
        $gaps = 0;
        $at = $root;
        foreach ($steps as $step) {
            $length = is_array($at) ? count($at) : 0;
            if ($step->kind === PathStep::INDEX && $step->index > $length) $gaps += $step->index - $length;
            if ($step->kind === PathStep::ITEMS) $at = $absent;
            elseif ($at instanceof \stdClass) $at = Values::child($at, (string) self::keyOf($step));
            elseif (is_array($at)) $at = $at[self::keyOf($step)] ?? $absent;
            else $at = $absent;
        }
        if ($gaps > $room['gaps']) return;
        $room['gaps'] -= $gaps;
        $at = null;

        $slot = &$root;
        $count = count($steps);
        foreach ($steps as $index => $step) {
            $last = $index === $count - 1;
            $next = $steps[$index + 1] ?? null;
            if ($step->kind === PathStep::ITEMS) {
                if (!is_array($slot)) return;
                if ($last) {
                    $slot[] = $value;
                    return;
                }
                $slot[] = self::make($next);
                $slot = &$slot[array_key_last($slot)];
                continue;
            }
            $key = self::keyOf($step);
            if ($slot instanceof \stdClass) {
                $name = (string) $key;
                $existing = Values::child($slot, $name);
                if ($last) {
                    if (!$keep || $existing === $absent) $slot->{$name} = $value;
                    return;
                }
                if (!self::holds($existing)) $slot->{$name} = self::make($next);
                // A second hold on a list would make each item added copy the whole list.
                $existing = null;
                $slot = &$slot->{$name};
            } elseif (is_array($slot) && is_int($key)) {
                for ($fill = count($slot); $fill < $key; $fill++) $slot[] = $absent;
                $existing = $slot[$key] ?? $absent;
                if ($last) {
                    if (!$keep || $existing === $absent) $slot[$key] = $value;
                    return;
                }
                if (!self::holds($existing)) $slot[$key] = self::make($next);
                $existing = null;
                $slot = &$slot[$key];
            } else {
                return;
            }
        }
    }

    /**
     * Keeps the row an empty input sits in, so the rows after it keep their indices.
     *
     * @param array<int, PathStep> $steps
     * @param mixed $node
     * @param array{gaps: int} $room
     */
    private static function keepRow(\stdClass $root, array $steps, $node, Store $resolver, array &$room): void
    {
        for ($end = count($steps) - 1; $end >= 0; $end--) {
            if ($steps[$end]->kind !== PathStep::INDEX) continue;
            $row = array_slice($steps, 0, $end + 1);
            $located = Store::locate($resolver, $node, $row);
            if ($located !== null && Derived::isObjectNode(Engine::resolveNode($located->node, $resolver))) {
                self::setAt($root, $row, new \stdClass(), $room, true);
                return;
            }
        }
    }

    /**
     * Settles a value read from a form by its schema. A row of objects no input named reads as `{}`, so
     * every row keeps its index, while other lists close their gaps. An unchecked box reads as `false`,
     * and a required list with nothing chosen as `[]`, since neither sends anything. That holds at
     * every depth, so an object nothing was sent for holds them too, unless it is one of the objects
     * around it, as in a schema that references itself. An optional one is filled only when that is all
     * it requires, so one that needs a text field stays absent. `$above` names those objects: a schema
     * by its hash, which a view's copies keep, and any other object by itself.
     *
     * @param mixed $node
     * @param mixed $value
     * @param array<int, mixed> $above
     * @return mixed
     */
    private static function settle($node, $value, Store $resolver, array $above = [], bool $filling = false)
    {
        $resolved = Engine::resolveNode($node, $resolver, $value);
        $rules = $resolved === null ? null : Derived::nonNullBranch($resolved, $resolver, $value);
        if (is_array($value)) {
            $items = $rules !== null && Values::get($rules, 'type') === 'array' ? Values::get($rules, 'items') : null;
            $rows = Derived::isObjectNode(Engine::resolveNode($items, $resolver));
            $list = [];
            foreach ($value as $item) {
                if ($item !== Values::absent() || $rows) $list[] = self::settle($items, $item === Values::absent() ? new \stdClass() : $item, $resolver, $above);
            }
            return $list;
        }
        $self = $rules === null ? null : (Values::get($rules, 'hash') ?? $rules);
        if (!$value instanceof \stdClass || $rules === null || ($filling && in_array($self, $above, true))) return $value;
        $inside = [...$above, $self];
        $properties = Values::get($rules, 'properties');
        $properties = $properties instanceof \stdClass ? $properties : new \stdClass();
        $required = Values::get($rules, 'required');
        $required = Values::isList($required) ? $required : [];
        foreach (Values::keys($value) as $key) {
            $child = Values::has($properties, $key) ? $properties->{$key} : Values::get($rules, 'additionalProperties');
            $value->{$key} = self::settle($child, $value->{$key}, $resolver, $inside);
        }
        foreach (get_object_vars($properties) as $key => $field) {
            $key = (string) $key;
            if (Values::has($value, $key)) continue;
            $type = self::fieldType($field, $resolver);
            if ($type === 'boolean') {
                $value->{$key} = false;
            } elseif ($type === 'array' && in_array($key, $required, true)) {
                $value->{$key} = [];
            } elseif ($type === 'object') {
                $filled = self::settle($field, new \stdClass(), $resolver, $inside, true);
                // An optional object is filled only when what it fills in is all it needs, so one with a
                // required text field nobody sent stays absent rather than failing.
                $resolvedField = Engine::resolveNode($field, $resolver);
                $needs = $resolvedField === null ? null : Values::get(Derived::nonNullBranch($resolvedField, $resolver), 'required');
                $complete = true;
                foreach (Values::isList($needs) ? $needs : [] as $name) {
                    if (!Values::has($filled, (string) $name)) $complete = false;
                }
                if ($filled instanceof \stdClass && get_object_vars($filled) !== []
                    && (in_array($key, $required, true) || !Values::isList($needs) || $complete)) {
                    $value->{$key} = $filled;
                }
            }
        }
        return $value;
    }

    /**
     * Reads names and texts, in the order a browser posts them, by the types of the schema.
     *
     * @param mixed $node
     * @param array<int, array{0: string, 1: string}> $entries
     * @return mixed
     */
    public static function read($node, array $entries, Store $resolver)
    {
        $result = new \stdClass();
        $count = count($entries);
        $room = ['gaps' => $count];
        foreach ($entries as [$name, $raw]) {
            $steps = Paths::parse($name);
            // A name takes at most 256 steps, and a key that starts with NUL is one nothing can hold.
            if ($steps === [] || count($steps) > self::MAX_STEPS) continue;
            foreach ($steps as $step) {
                if ($step->kind === PathStep::INDEX && $step->index >= $count) continue 2;
                if ($step->kind === PathStep::KEY && $step->key !== '' && $step->key[0] === "\0") continue 2;
            }
            $field = Store::locate($resolver, $node, $steps);
            if ($field === null) continue;

            if ($raw === '') {
                // Clearing a nullable field is how a form sets it to null.
                if (Derived::takesNull($field->node, $resolver) && self::fieldType($field->node, $resolver) !== 'array') self::setAt($result, $steps, null, $room);
                else self::keepRow($result, $steps, $node, $resolver, $room);
                continue;
            }

            $resolved = Engine::resolveNode($field->node, $resolver);
            // A name given several times, or written tags[], fills an array field.
            if ($resolved !== null && Values::get($resolved, 'type') === 'array' && $steps[count($steps) - 1]->kind !== PathStep::ITEMS) {
                $steps[] = new PathStep(PathStep::ITEMS);
                $field = Store::locate($resolver, $node, $steps);
                if ($field === null) continue;
            }
            self::setAt($result, $steps, self::readText($raw, self::fieldType($field->node, $resolver)), $room);
        }
        return self::settle($node, $result, $resolver);
    }
}
